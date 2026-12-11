<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Fiscal\Models\NumeracaoOcorrencia;
use App\Models\User;
use App\Notifications\FiscalAlertNotification;
use App\Modules\Fiscal\Support\PackDoPedido;
use App\Services\NFe\NFeCertificateService;
use App\Services\NFe\NFeContingenciaService;
use App\Services\NFe\NFeDanfeService;
use App\Services\NFe\NFeWebserviceService;
use App\Services\NFe\NFeXmlBuilderService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SimpleXMLElement;

/**
 * Orquestra a emissão da NF-e de um pedido pago (Etapas 1-4 do plano) e o
 * cancelamento (Etapa 5).
 *
 * issue() agora É chamado de dentro de um job de fila (GenerateInvoiceJob) e
 * portanto LANÇA exceção em falha técnica (conexão, SOAP, certificado,
 * resposta ilegível da SEFAZ) — é assim que o retry/backoff nativo do
 * Laravel funciona. Uma resposta definitiva da SEFAZ (autorizada, rejeitada
 * ou denegada) nunca lança: já é um resultado terminal, tentar de novo com
 * os mesmos dados não muda o resultado. Falta de certificado configurado
 * também não lança (não é algo que um retry de minutos resolve).
 */
class InvoiceService
{
    public function __construct(
        private readonly NFeXmlBuilderService $xmlBuilder,
        private readonly NFeCertificateService $certificateService,
        private readonly NFeWebserviceService $webservice,
        private readonly NFeDanfeService $danfeService,
        private readonly PackDoPedido $pack,
        private readonly NFeContingenciaService $contingencia,
    ) {
    }

    /** cStat 656 — a SEFAZ-SP bloqueia o CNPJ por excesso de requisições. */
    private const CSTAT_CONSUMO_INDEVIDO = '656';

    private const CACHE_CONSUMO_INDEVIDO = 'nfe.consumo_indevido_ate';

    /**
     * cStat 204 — "Duplicidade de NF-e": a MESMA chave já está autorizada.
     * Não confundir com 539 (mesmo número, chave diferente).
     */
    private const CSTAT_DUPLICIDADE_MESMA_CHAVE = '204';

    /**
     * Até quando a SEFAZ está nos barrando por consumo indevido (656), ou
     * null se está liberado. Quem emite em lote consulta isto ANTES de
     * começar — insistir durante a punição só renova a punição.
     */
    public function bloqueadoPorConsumoIndevidoAte(): ?string
    {
        return Cache::get(self::CACHE_CONSUMO_INDEVIDO);
    }

    public function issue(Order $order): Invoice
    {
        $order->loadMissing('invoice');

        // ATÉ 2026-08-21, pedidos do Mercado Livre paravam aqui: a conta
        // estava configurada pro PRÓPRIO Mercado Livre emitir a NF-e do
        // vendedor (confirmado ao vivo 2026-08-02 — chave de acesso real,
        // mesmo CNPJ/CPF do pedido, DANFE deles), e submeter nota nossa em
        // cima disso era rejeitado pela API ("Access denied, you must use
        // the biller of MercadoLibre", pedido #243, 2026-08-12) e
        // duplicaria a nota. O usuário reconfigurou a emissão fiscal da
        // conta ML pra "emissor próprio" (self-billing) nesse dia — a
        // API voltou a aceitar `packs/{id}/fiscal_documents` (ver
        // MercadoLivreDriver::submitInvoice()), confirmado ao vivo nos
        // pedidos #390/#411/#543, que estavam com o envio travado no
        // Mercado Livre em substatus=invoice_pending exatamente por nunca
        // ter recebido nota nenhuma.
        //
        // RESTAURADO 2026-08-22 (pedido explícito do usuário, achado real:
        // um pedido novo do ML saiu marcado STATUS_EXTERNAL de novo, sem
        // XML nenhum pra anexar/liberar a etiqueta lá — regressão de um
        // revert desfeito por engano no dia 21, sem causa raiz registrada
        // nos dois commits de revert). A partir daqui, pedido do Mercado
        // Livre volta a seguir o MESMO fluxo de emissão real de qualquer
        // outro canal (Shopee/Amazon já emitem nota própria normalmente) —
        // GenerateInvoiceJob já dispara SubmitInvoiceToChannelJob quando
        // autorizada, pra qualquer origin fora de STORE/MANUAL_INVOICE.
        // Pedido antigo que ficou com Invoice.status=STATUS_EXTERNAL é
        // convertido em pendente de verdade pelo bloco
        // convertExternalToPending() logo abaixo, reaproveitando a mesma
        // linha em vez de duplicar.

        if ($order->invoice && in_array($order->invoice->status, [
            Invoice::STATUS_AUTHORIZED,
            Invoice::STATUS_DENIED,
        ], true)) {
            // Só AUTHORIZED e DENIED são resposta definitiva de verdade.
            // AUTHORIZED: já emitida, reemitir duplicaria a nota.
            // DENIED (cStat 110/301/302 — normalmente irregularidade de
            // CNPJ/IE do emissor): SEFAZ queima esse número, reenviar o
            // mesmo dado nunca muda o resultado — precisa de intervenção
            // manual (regularizar cadastro), não de retry automático.
            //
            // BUG REAL 2026-08-10 (pedido #215): REJECTED estava nesse
            // mesmo grupo até aqui — mas rejeição (qualquer outro cStat,
            // ex: 778 "NCM inexistente") é um erro de DADO, corrigível: a
            // SEFAZ nunca chegou a registrar essa chave, o número
            // reservado nunca foi consumido de verdade. Tratar como
            // terminal fazia o retry que já existe em
            // ProductFiscalController::retryStuckInvoices() (corrigir o
            // cadastro do produto e redisparar) nunca ter efeito nenhum —
            // ficava rejeitada pra sempre mesmo depois do dado corrigido.
            return $order->invoice;
        }

        // Carrinho do Mercado Livre: daqui pra baixo o pedido titular é
        // enxergado com os itens e o valor de todos os pedidos do carrinho —
        // toda montagem de XML (primeira, rebuild, 539) sai completa. Ver
        // PackDoPedido::pedidoFiscal().
        $order = $this->pack->pedidoFiscal($order);

        // Pedido antigo que ficou marcado como STATUS_EXTERNAL (Mercado
        // Livre, antes da mudança 2026-08-22 acima) nunca teve XML/numero
        // real reservado — trata como se não existisse nenhuma nota ainda,
        // mas reaproveitando a MESMA linha (order_id é unique) em vez de
        // tentar criar uma nova, que violaria a constraint.
        if ($order->invoice && $order->invoice->status === Invoice::STATUS_EXTERNAL) {
            $invoice = $this->convertExternalToPending($order->invoice, $order);
        } else {
            $invoice = $order->invoice ?? $this->createPendingInvoice($order);
        }

        // Contingência SVC-AN ativa (SEFAZ-SP fora, 11/12/2026): nota presa
        // que nunca teve resposta da SEFAZ-SP é remontada e reassinada com
        // tpEmis 6, mesma série e número, e vai para a SVC-AN. Não passa
        // pela consulta por chave abaixo, que iria para a SEFAZ-SP fora do
        // ar. Nota com qualquer sinal de resposta da SP fica como está.
        if ($this->precisaIrParaContingencia($invoice)) {
            $bloqueio = $this->motivoParaNaoReemitirEmContingencia($invoice);

            if ($bloqueio !== null) {
                Log::channel('stripe')->warning('nfe.contingencia.reemissao_bloqueada', [
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'numero' => $invoice->numero,
                    'motivo' => $bloqueio,
                ]);

                return $invoice;
            }

            if (! $this->certificateService->isConfigured()) {
                return $invoice;
            }

            $invoice = $this->remontarEmContingencia($invoice, $order);
            $this->signAndSend($invoice);

            return $invoice->fresh();
        }

        // BUG REAL 2026-10-19 (pedido #3279, Rubens): a 1ª tentativa deu
        // "Empty reply from server", mas a SEFAZ tinha autorizado a nota
        // 2-3154. O retry reenviou a mesma chave, voltou 204 (duplicidade
        // da MESMA chave), o 204 caiu na regra do 539 e o pedido ganhou uma
        // segunda nota autorizada (2-3156); a 3154 teve de ser cancelada à
        // mão. Nota que já pode ter chegado à SEFAZ (assinada, enviada sem
        // resposta ou respondida com 204) é consultada por chave ANTES de
        // qualquer reenvio ou número novo.
        if ($this->podeJaEstarNaSefaz($invoice) && $this->certificateService->isConfigured()) {
            $invoice = $this->reconcileSent($invoice);

            if (in_array($invoice->status, [Invoice::STATUS_AUTHORIZED, Invoice::STATUS_DENIED], true)) {
                return $invoice;
            }
        }

        // Achado real 2026-08-08 (pedido #188): a nota ficou pendente com
        // um XML montado a partir de dado fiscal incompleto (retorno de um
        // canal sem CST de PIS/COFINS preenchido); consertar o cadastro do
        // produto e mandar tentar de novo (ProductFiscalController) não
        // adiantava nada — createPendingInvoice() só roda a primeira vez
        // por pedido (de propósito, pra nunca pular número de NF-e), então
        // toda retentativa seguinte reaproveitava o MESMO XML antigo, já
        // gravado em disco, sem nunca reconstruir com o dado corrigido.
        // Enquanto ainda está pending (nunca chegou a ser assinada/enviada
        // — status muda pra 'signed' assim que signAndSend() começa) OU já
        // foi rejeitada (SEFAZ nunca registrou essa chave de verdade, ver
        // comentário acima), reconstruir com o mesmo número já reservado é
        // seguro: a chave pode mudar (tem componente aleatório), mas como
        // a SEFAZ nunca autorizou a chave antiga, não sobra nada pra
        // invalidar.
        // Rejeição 539 (duplicidade de número) é a única em que reaproveitar
        // o número reservado é rejeição garantida pra sempre — a SEFAZ está
        // dizendo que aquele número já foi consumido por outra chave. Ver
        // reserveNewNumber(); pedido #1604 ficou preso nesse laço.
        if ($invoice->status === Invoice::STATUS_REJECTED && $this->rejeitadaPorDuplicidade($invoice)) {
            $invoice = $this->reserveNewNumber($invoice, $order);
        } elseif (in_array($invoice->status, [Invoice::STATUS_PENDING, Invoice::STATUS_REJECTED], true)) {
            $invoice = $this->rebuildPendingInvoice($invoice, $order);
        }

        if (! $this->certificateService->isConfigured()) {
            Log::channel('stripe')->info('nfe.issue.blocked_no_certificate', ['order_id' => $order->id, 'invoice_id' => $invoice->id]);

            return $invoice;
        }

        $this->signAndSend($invoice);

        return $invoice->fresh();
    }

    /**
     * Nota que ainda não saiu e foi montada fora da contingência (tpEmis 1),
     * com a contingência ativa agora.
     */
    private function precisaIrParaContingencia(Invoice $invoice): bool
    {
        return in_array($invoice->status, [Invoice::STATUS_PENDING, Invoice::STATUS_SIGNED, Invoice::STATUS_SENT, Invoice::STATUS_REJECTED], true)
            && ! in_array(NFeContingenciaService::tpEmisDaChave($invoice->chave_acesso), [NFeContingenciaService::TP_EMIS_SVCAN, NFeContingenciaService::TP_EMIS_SVCRS], true)
            && $this->contingencia->ativa();
    }

    /**
     * TRAVA da reemissão em contingência. Remontar com tpEmis 6 muda a chave;
     * se a SEFAZ-SP tiver recebido a nota original, o mesmo número ficaria
     * com duas chaves (uma delas autorizada lá). Só reemite se não há NADA
     * vindo da SEFAZ-SP: nem protocolo, nem recibo, nem resposta registrada.
     * Com qualquer um deles, espera a SP voltar e a consulta por chave
     * resolver. Devolve o motivo do bloqueio, ou null se pode reemitir.
     */
    public function motivoParaNaoReemitirEmContingencia(Invoice $invoice): ?string
    {
        if ($invoice->protocolo_autorizacao) {
            return 'já tem protocolo de autorização';
        }

        if ($invoice->status === Invoice::STATUS_SENT) {
            return 'a SEFAZ-SP respondeu ao envio (status sent): espera a consulta quando ela voltar';
        }

        if (in_array($invoice->status, [Invoice::STATUS_REJECTED, Invoice::STATUS_DENIED, Invoice::STATUS_AUTHORIZED], true)) {
            return "a SEFAZ-SP já respondeu ({$invoice->status})";
        }

        if (trim((string) $invoice->motivo_rejeicao) !== '') {
            return 'há resposta da SEFAZ-SP registrada: '.mb_substr((string) $invoice->motivo_rejeicao, 0, 80);
        }

        $xml = $invoice->xml_path ? (string) rescue(fn () => Storage::disk('local')->get($invoice->xml_path), '', report: false) : '';

        foreach (['<nRec>' => 'recibo (nRec)', '<protNFe' => 'protocolo', '<retEnviNFe' => 'resposta da SEFAZ'] as $marca => $oQue) {
            if (str_contains($xml, $marca)) {
                return "o XML guardado tem {$oQue}";
            }
        }

        if ($invoice->status === Invoice::STATUS_SIGNED && $invoice->updated_at !== null && $invoice->updated_at->gt(now()->subMinutes(10))) {
            return 'assinada há menos de 10 min: o envio pode estar em andamento';
        }

        return null;
    }

    /**
     * Remonta a nota com tpEmis 6 (o builder lê a contingência ativa), com a
     * MESMA série e o MESMO número. A série vem da chave, que é o que a
     * SEFAZ conhece (a coluna já mentiu, ver proximoNumero()). O XML antigo
     * fica guardado em invoices/{pedido}/auditoria/ para o contador.
     */
    private function remontarEmContingencia(Invoice $invoice, Order $order): Invoice
    {
        $chaveAntiga = (string) $invoice->chave_acesso;
        $serie = strlen($chaveAntiga) === 44 ? (int) substr($chaveAntiga, 22, 3) : (int) $invoice->serie;
        $auditoria = null;

        if ($invoice->xml_path && Storage::disk('local')->exists($invoice->xml_path)) {
            $auditoria = "invoices/{$order->id}/auditoria/nfe-{$chaveAntiga}-antes-da-contingencia-".now()->format('Ymd-His').'.xml';
            Storage::disk('local')->put($auditoria, Storage::disk('local')->get($invoice->xml_path));
        }

        ['xml' => $xml, 'chave' => $chave] = $this->xmlBuilder->build($order, (int) $invoice->numero, $serie);

        if (NFeContingenciaService::tpEmisDaChave($chave) !== NFeContingenciaService::TP_EMIS_SVCAN) {
            throw new RuntimeException('A nota remontada não saiu com tpEmis 6 (contingência SVC-AN); nada foi enviado.');
        }

        $xmlPath = "invoices/{$order->id}/nfe-{$chave}.xml";
        Storage::disk('local')->put($xmlPath, $xml);

        if ($invoice->xml_path && $invoice->xml_path !== $xmlPath && $auditoria) {
            Storage::disk('local')->delete($invoice->xml_path);
        }

        Log::channel('stripe')->warning('nfe.contingencia.remontada', [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'serie' => $serie,
            'numero' => $invoice->numero,
            'chave_antiga' => $chaveAntiga,
            'chave_nova' => $chave,
            'xml_antigo' => $auditoria,
        ]);

        $invoice->update([
            ...$this->identidadeFiscal($order),
            'status' => Invoice::STATUS_PENDING,
            'serie' => $serie,
            'chave_acesso' => $chave,
            'xml_path' => $xmlPath,
            'valor_total' => $order->total,
            'motivo_rejeicao' => null,
        ]);

        return $invoice->fresh();
    }

    /** cStat 539 — "Duplicidade de NF-e com diferença na Chave de Acesso". */
    private function rejeitadaPorDuplicidade(Invoice $invoice): bool
    {
        $motivo = (string) $invoice->motivo_rejeicao;

        // 204 também diz "Duplicidade", mas é a própria nota já autorizada:
        // queimar o número aqui gera uma segunda nota pro mesmo pedido.
        if ($this->rejeitadaPorMesmaChave($invoice)) {
            return false;
        }

        return str_contains($motivo, '539') || stripos($motivo, 'duplicidade') !== false;
    }

    private function rejeitadaPorMesmaChave(Invoice $invoice): bool
    {
        return $invoice->status === Invoice::STATUS_REJECTED
            && str_starts_with((string) $invoice->motivo_rejeicao, self::CSTAT_DUPLICIDADE_MESMA_CHAVE.' ');
    }

    /**
     * `signed`: a falha pode ter sido na volta (a SEFAZ recebeu e autorizou,
     * a resposta se perdeu). `sent`: enviada sem protocolo na resposta.
     * 204: a SEFAZ já disse que esta chave está autorizada.
     */
    private function podeJaEstarNaSefaz(Invoice $invoice): bool
    {
        return $invoice->chave_acesso !== null
            && (in_array($invoice->status, [Invoice::STATUS_SIGNED, Invoice::STATUS_SENT], true)
                || $this->rejeitadaPorMesmaChave($invoice));
    }

    /**
     * O próximo número de NF-e da série configurada.
     *
     * BUG REAL 2026-09-07 (pedido #1604, "a nota da Amanda não saiu"): a
     * conta olhava só a COLUNA `numero`, e a coluna mente. O
     * BlingInvoiceImporter sobrescrevia serie/numero de uma nota que o
     * nosso sistema já tinha emitido e autorizado, trocando pela numeração
     * interna do Bling — o pedido #1603 saiu autorizado na SEFAZ como
     * série 2 nº 2037 e virou "série 3 nº 119" no banco. Com o 2037 fora do
     * alcance de `max(numero) where serie = 2`, o pedido seguinte reservou
     * 2037 de novo e a SEFAZ devolveu **539 — Duplicidade de NF-e com
     * diferença na Chave de Acesso**. A etiqueta nunca saiu porque a Shopee
     * exige a nota antes de liberar o envio.
     *
     * A chave de acesso não mente: série e número estão gravados DENTRO
     * dela (posições 22-24 e 25-33), e ela é o que a SEFAZ registrou. Então
     * o número novo é o maior entre o que a coluna diz e o que as chaves
     * dizem.
     *
     * Feito em PHP, não em SQL: `SUBSTRING`/`CAST` mudam de nome entre
     * MySQL (produção) e SQLite (testes), e a tabela inteira são ~1,2 mil
     * linhas de uma coluna curta — o custo é irrelevante perto de emitir
     * uma nota com número queimado.
     */
    private function proximoNumero(): int
    {
        $serie = (int) config('nfe.serie');
        $ambiente = config('nfe.ambiente');

        $maxColuna = (int) (Invoice::query()
            ->where('serie', $serie)
            ->where('ambiente', $ambiente)
            ->lockForUpdate()
            ->max('numero') ?? 0);

        $serieNaChave = str_pad((string) $serie, 3, '0', STR_PAD_LEFT);

        $maxChave = Invoice::query()
            ->where('ambiente', $ambiente)
            ->whereNotNull('chave_acesso')
            ->pluck('chave_acesso')
            ->reduce(function (int $maior, ?string $chave) use ($serieNaChave) {
                if ($chave === null || strlen($chave) !== 44 || substr($chave, 22, 3) !== $serieNaChave) {
                    return $maior;
                }

                return max($maior, (int) substr($chave, 25, 9));
            }, 0);

        return max($maxColuna, $maxChave, (int) config('nfe.numero_inicial')) + 1;
    }

    /**
     * Queima o número atual e reserva um novo pra MESMA linha de nota.
     *
     * Só pra rejeição de duplicidade (539): nesse caso — e só nesse — a
     * SEFAZ está dizendo que o número JÁ foi consumido por outra chave, ou
     * seja, reenviar com o mesmo número é rejeição garantida pra sempre.
     * Em toda outra rejeição o número continua livre e o retry reaproveita
     * ele (ver rebuildPendingInvoice()), que é o certo pra não abrir buraco
     * na numeração fiscal à toa.
     */
    private function reserveNewNumber(Invoice $invoice, Order $order): Invoice
    {
        return DB::transaction(function () use ($invoice, $order) {
            $numero = $this->proximoNumero();

            ['xml' => $xml, 'chave' => $chave] = $this->xmlBuilder->build($order, $numero);

            if ($invoice->xml_path) {
                Storage::disk('local')->delete($invoice->xml_path);
            }

            $xmlPath = "invoices/{$order->id}/nfe-{$chave}.xml";
            Storage::disk('local')->put($xmlPath, $xml);

            Log::channel('stripe')->warning('nfe.numero_queimado_por_duplicidade', [
                'order_id' => $order->id,
                'invoice_id' => $invoice->id,
                'numero_antigo' => $invoice->numero,
                'numero_novo' => $numero,
            ]);

            // Número pulado = existe na SEFAZ uma nota com ele que o sistema
            // não tem. Fica registrado pro painel e pro fechamento do mês:
            // o XML dela é um dos que o contador vai sentir falta.
            NumeracaoOcorrencia::query()->create([
                'tipo' => NumeracaoOcorrencia::TIPO_DUPLICIDADE,
                'ambiente' => (string) config('nfe.ambiente'),
                'serie' => (int) $invoice->serie,
                'numero_inicial' => (int) $invoice->numero,
                'numero_final' => (int) $invoice->numero,
                'motivo' => $invoice->motivo_rejeicao,
                'invoice_id' => $invoice->id,
                'order_id' => $order->id,
            ]);

            $admins = User::query()->where('role', User::ROLE_ADMIN)->get();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new FiscalAlertNotification(
                    "NF-e nº {$invoice->numero} série {$invoice->serie} já existia na SEFAZ (duplicidade). O pedido #{$order->id} foi para o nº {$numero}. Confira de quem é a nota {$invoice->numero} no Fechamento fiscal.",
                    route('admin.notas-fiscais.fechamento'),
                ));
            }

            $invoice->update([
                ...$this->identidadeFiscal($order),
                'status' => Invoice::STATUS_PENDING,
                'serie' => (int) config('nfe.serie'),
                'numero' => $numero,
                'valor_total' => $order->total,
                'chave_acesso' => $chave,
                'xml_path' => $xmlPath,
                'motivo_rejeicao' => null,
            ]);

            return $invoice->fresh();
        });
    }

    /**
     * Reconstrói o XML de uma nota que reservou número mas nunca chegou a
     * ser assinada/enviada (ver comentário em issue()) — mesmo número,
     * possivelmente chave nova (tem componente aleatório no XML da
     * biblioteca), arquivo antigo sobrescrito.
     */
    private function rebuildPendingInvoice(Invoice $invoice, Order $order): Invoice
    {
        ['xml' => $xml, 'chave' => $chave] = $this->xmlBuilder->build($order, $invoice->numero);

        if ($invoice->xml_path && $invoice->chave_acesso !== $chave) {
            Storage::disk('local')->delete($invoice->xml_path);
        }

        $xmlPath = "invoices/{$order->id}/nfe-{$chave}.xml";
        Storage::disk('local')->put($xmlPath, $xml);
        // valor_total junto: numa nota de carrinho o rebuild pode ter mudado
        // o que entra nela (irmão chegou ou foi cancelado).
        $invoice->update([
            ...$this->identidadeFiscal($order),
            'chave_acesso' => $chave,
            'xml_path' => $xmlPath,
            'valor_total' => $order->total,
        ]);

        return $invoice->fresh();
    }

    /**
     * Identidade fiscal que vale pra toda nota criada aqui: quem emite e se
     * a operação é de saída ou de entrada.
     *
     * `entrada` é o caso da devolução de VENDA: a mercadoria volta pra cá e
     * quem emite a nota é o próprio vendedor, então o documento é de entrada
     * (tpNF=0 no XML, ver NFeXmlBuilderService). Todo o resto — venda comum,
     * carrinho, nota manual — é saída.
     *
     * Emitente gravado na linha, e não só no XML, porque a listagem de notas
     * precisa dizer quem emitiu sem reabrir arquivo nenhum.
     *
     * @return array<string, mixed>
     */
    private function identidadeFiscal(Order $order): array
    {
        $company = Company::query()->first();

        return [
            'origem' => Invoice::ORIGEM_PEDIDO,
            'operation_type' => $order->fiscal_operation_type === 'sales_return' ? 'entrada' : 'saida',
            'emitente_nome' => $company?->razao_social,
            'emitente_documento' => $company ? preg_replace('/\D/', '', (string) $company->cnpj) : null,
        ];
    }

    /**
     * Cria a linha pendente (numero/chave reservados) e guarda o XML ainda
     * não assinado. Feito uma única vez por pedido — retries reaproveitam a
     * MESMA linha (mesmo numero), nunca reservam um novo numero de NF-e.
     */
    private function createPendingInvoice(Order $order): Invoice
    {
        try {
            return DB::transaction(function () use ($order) {
                $numero = $this->proximoNumero();

                ['xml' => $xml, 'chave' => $chave] = $this->xmlBuilder->build($order, $numero);

                $invoice = Invoice::create([
                    'order_id' => $order->id,
                    ...$this->identidadeFiscal($order),
                    'status' => Invoice::STATUS_PENDING,
                    'ambiente' => config('nfe.ambiente'),
                    'serie' => config('nfe.serie'),
                    'numero' => $numero,
                    // NFeXmlBuilderService::build() usa $order->total como vNF
                    // (valor total da NF-e) — guardamos o mesmo valor aqui pra
                    // poder somar/consultar sem precisar reabrir o XML.
                    'valor_total' => $order->total,
                    'chave_acesso' => $chave,
                ]);

                $xmlPath = "invoices/{$order->id}/nfe-{$chave}.xml";
                Storage::disk('local')->put($xmlPath, $xml);
                $invoice->update(['xml_path' => $xmlPath]);

                return $invoice;
            });
        } catch (QueryException $exception) {
            // Corrida rara: duas execuções concorrentes pro mesmo pedido
            // (ex: retry manual cruzando com o automático). unique(order_id)
            // barra a segunda no banco — em vez de quebrar, reaproveita a
            // linha que a primeira já criou.
            // Por order_id, não $order->fresh(): o pedido de um carrinho
            // chega aqui como modelo não persistido (PackDoPedido::pedidoFiscal).
            $existing = Invoice::query()->where('order_id', $order->id)->first();

            if (! $existing) {
                throw $exception;
            }

            return $existing;
        }
    }

    /**
     * Converte uma linha antiga marcada STATUS_EXTERNAL (serie=0,
     * numero=order_id — nunca era uma NF-e real, ver comentário em
     * issue()) numa nota pendente de verdade: reserva um numero real na
     * série configurada e monta o XML, igual createPendingInvoice(), mas
     * fazendo UPDATE na mesma linha em vez de criar outra (order_id é
     * unique).
     */
    private function convertExternalToPending(Invoice $invoice, Order $order): Invoice
    {
        return DB::transaction(function () use ($invoice, $order) {
            $numero = $this->proximoNumero();

            ['xml' => $xml, 'chave' => $chave] = $this->xmlBuilder->build($order, $numero);

            $xmlPath = "invoices/{$order->id}/nfe-{$chave}.xml";
            Storage::disk('local')->put($xmlPath, $xml);

            $invoice->update([
                ...$this->identidadeFiscal($order),
                'status' => Invoice::STATUS_PENDING,
                'ambiente' => config('nfe.ambiente'),
                'serie' => config('nfe.serie'),
                'numero' => $numero,
                'valor_total' => $order->total,
                'chave_acesso' => $chave,
                'xml_path' => $xmlPath,
            ]);

            return $invoice->fresh();
        });
    }

    /**
     * Pergunta à SEFAZ o que aconteceu com uma nota que ficou em `sent`
     * (também `signed` e rejeitada com 204, ver podeJaEstarNaSefaz()).
     *
     * BURACO REAL, achado em 2026-09-07 nos pedidos do Mercado Livre: o
     * envio é síncrono, mas quando a resposta vem sem protocolo
     * reconhecível (falha de comunicação, timeout do lado da SEFAZ, lote em
     * processamento) o código grava `sent`, lança e vai embora. **Nada
     * nunca mais olhava pra essa nota.** Ela não é rejeitada nem
     * autorizada: fica num limbo em que o canal não libera o envio e a
     * etiqueta nunca sai — e reemitir às cegas arrisca duplicar uma NF-e
     * que talvez esteja autorizada lá.
     *
     * A consulta por chave é a única resposta confiável. Três desfechos:
     *
     * - **autorizada de verdade** (cStat 100): adota o protocolo, monta o
     *   nfeProc e a DANFE — o resto do fluxo segue como se nunca tivesse
     *   travado.
     * - **denegada** (110/301/302): terminal, igual ao caminho normal.
     * - **nunca chegou lá** (217 "NF-e não consta na base"): volta pra
     *   `pending` com o MESMO número. Esse número não foi consumido na
     *   SEFAZ, então reenviar é seguro e não abre buraco na numeração.
     */
    public function reconcileSent(Invoice $invoice): Invoice
    {
        if (! $this->podeJaEstarNaSefaz($invoice)) {
            return $invoice;
        }

        $certificate = $this->certificateService->load();
        $response = $this->webservice->consultarChave($invoice->chave_acesso, $certificate);

        $result = new SimpleXMLElement($response);
        $result->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        $cStatConsulta = (string) ($result->xpath('//n:retConsSitNFe/n:cStat')[0] ?? $result->xpath('//cStat')[0] ?? '');
        $xMotivoConsulta = (string) ($result->xpath('//n:retConsSitNFe/n:xMotivo')[0] ?? $result->xpath('//xMotivo')[0] ?? '');

        $infProt = $result->xpath('//n:protNFe/n:infProt')[0] ?? $result->xpath('//protNFe/infProt')[0] ?? null;

        Log::channel('stripe')->info('nfe.reconcile_sent', [
            'invoice_id' => $invoice->id,
            'order_id' => $invoice->order_id,
            'chave' => $invoice->chave_acesso,
            'cStat_consulta' => $cStatConsulta,
            'tem_protocolo' => $infProt !== null,
        ]);

        // 217: a SEFAZ nunca recebeu esta nota. O número continua livre —
        // devolve pra pendente pra reenviar com ele mesmo.
        if ($infProt === null) {
            $invoice->update([
                'status' => Invoice::STATUS_PENDING,
                'motivo_rejeicao' => $cStatConsulta !== ''
                    ? "Não consta na SEFAZ ({$cStatConsulta} - {$xMotivoConsulta}) — será reenviada com o mesmo número."
                    : null,
            ]);

            return $invoice->fresh();
        }

        $cStat = (string) $infProt->cStat;
        $xMotivo = (string) $infProt->xMotivo;

        if ($cStat === '100') {
            $signedXml = Storage::disk('local')->get($invoice->xml_path);
            $nfeProcXml = \NFePHP\NFe\Complements::toAuthorize($signedXml, $response);

            $invoice->update([
                'status' => Invoice::STATUS_AUTHORIZED,
                'protocolo_autorizacao' => (string) $infProt->nProt,
                'autorizada_em' => now(),
                'motivo_rejeicao' => null,
            ]);
            Storage::disk('local')->put($invoice->xml_path, $nfeProcXml);

            $danfePath = "invoices/{$invoice->order_id}/danfe-{$invoice->chave_acesso}.pdf";
            Storage::disk('local')->put($danfePath, $this->danfeService->generate($nfeProcXml, $invoice->order));
            $invoice->update(['danfe_path' => $danfePath]);

            return $invoice->fresh();
        }

        $invoice->update([
            'status' => in_array($cStat, ['110', '301', '302'], true) ? Invoice::STATUS_DENIED : Invoice::STATUS_REJECTED,
            'motivo_rejeicao' => "{$cStat} - {$xMotivo}",
        ]);

        return $invoice->fresh();
    }

    private function signAndSend(Invoice $invoice): void
    {
        $xml = Storage::disk('local')->get($invoice->xml_path);
        $certificate = $this->certificateService->load();
        $signedXml = $this->webservice->sign($xml, $certificate);

        $invoice->update(['status' => Invoice::STATUS_SIGNED]);
        Storage::disk('local')->put($invoice->xml_path, $signedXml);

        if (NFeContingenciaService::contingenciaDoXml($signedXml) !== null) {
            // SVC-AN: a sped-nfe reassina antes de enviar; guarda o que foi.
            ['response' => $response, 'xml' => $enviado] = $this->webservice->enviar($signedXml, $invoice->id, $certificate);

            if ($enviado !== $signedXml) {
                $signedXml = $enviado;
                Storage::disk('local')->put($invoice->xml_path, $signedXml);
            }
        } else {
            $response = $this->webservice->enviarESincronizar($signedXml, $invoice->id, $certificate);
        }
        $invoice->update(['status' => Invoice::STATUS_SENT]);

        $result = new SimpleXMLElement($response);
        $result->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        $protNFe = $result->xpath('//n:protNFe/n:infProt') ?: $result->xpath('//protNFe/infProt');
        $infProt = $protNFe[0] ?? null;

        if (! $infProt) {
            // Sem protNFe quase nunca é "resposta ilegível": é uma rejeição
            // do LOTE, que vem em retEnviNFe/cStat e o código ignorava,
            // devolvendo "resposta sem protocolo reconhecível" pra tudo.
            //
            // BUG REAL 2026-09-07: 4 notas do Mercado Livre ficaram em
            // `sent` repetindo esse erro genérico. A resposta de verdade
            // era **656 - Rejeição: Consumo Indevido** — a SEFAZ-SP tinha
            // bloqueado o CNPJ por excesso de requisições (uma varredura
            // minha mandou ~100 notas de uma vez). Sem ler o cStat do lote,
            // o retry insistia e realimentava o próprio bloqueio.
            $cStatLote = (string) ($result->xpath('//n:retEnviNFe/n:cStat')[0] ?? $result->xpath('//retEnviNFe/cStat')[0] ?? '');
            $xMotivoLote = (string) ($result->xpath('//n:retEnviNFe/n:xMotivo')[0] ?? $result->xpath('//retEnviNFe/xMotivo')[0] ?? '');

            // O lote não foi recebido, então este número NÃO foi consumido
            // na SEFAZ: volta pra pendente e reenvia com ele mesmo depois.
            $invoice->update([
                'status' => Invoice::STATUS_PENDING,
                'motivo_rejeicao' => $cStatLote !== '' ? "{$cStatLote} - {$xMotivoLote}" : null,
            ]);

            if ($cStatLote === self::CSTAT_CONSUMO_INDEVIDO) {
                // A SEFAZ-SP libera sozinha depois de ~1h. Insistir antes
                // disso só renova a punição, então a espera fica registrada
                // pra qualquer caminho automático respeitar.
                Cache::put(self::CACHE_CONSUMO_INDEVIDO, now()->addHour()->toDateTimeString(), now()->addHour());

                Log::channel('stripe')->warning('nfe.consumo_indevido', [
                    'invoice_id' => $invoice->id,
                    'order_id' => $invoice->order_id,
                    'liberado_em' => now()->addHour()->toDateTimeString(),
                ]);
            }

            throw new RuntimeException($cStatLote !== ''
                ? "SEFAZ recusou o lote: {$cStatLote} - {$xMotivoLote}"
                : 'Resposta da SEFAZ sem protocolo reconhecível.');
        }

        $cStat = (string) $infProt->cStat;
        $xMotivo = (string) $infProt->xMotivo;

        // 100 = autorizada; 110/301/302 = denegada; qualquer outro = rejeitada
        if ($cStat === '100') {
            // Achado real 2026-08-07: o XML gravado depois de autorizada
            // era o mesmo signedXml de antes (só o NFe assinado, sem o
            // protocolo de autorização) — a Shopee rejeitava o upload
            // ("Please upload a valid Invoice XML file.") porque isso não é
            // o documento fiscal completo. O padrão (e o que qualquer
            // consumidor externo espera) é o "nfeProc": NFe + protNFe da
            // SEFAZ combinados num XML só — Complements::toAuthorize() é o
            // helper da própria sped-nfe pra montar isso, não precisa
            // construir na mão.
            $nfeProcXml = \NFePHP\NFe\Complements::toAuthorize($signedXml, $response);

            $invoice->update([
                'status' => Invoice::STATUS_AUTHORIZED,
                'protocolo_autorizacao' => (string) $infProt->nProt,
                'autorizada_em' => now(),
                // Limpa o motivo de uma rejeição anterior, se essa nota já
                // tinha sido tentada e falhado antes de agora autorizar —
                // mesma classe de bug (mensagem de erro velha sobrevivendo
                // a um sucesso posterior) já achada e corrigida em
                // ChannelShippingService::confirm() 2026-08-08.
                'motivo_rejeicao' => null,
            ]);
            Storage::disk('local')->put($invoice->xml_path, $nfeProcXml);

            $danfePath = "invoices/{$invoice->order_id}/danfe-{$invoice->chave_acesso}.pdf";
            Storage::disk('local')->put($danfePath, $this->danfeService->generate($nfeProcXml, $invoice->order));
            $invoice->update(['danfe_path' => $danfePath]);
        } elseif (in_array($cStat, ['110', '301', '302'], true)) {
            $invoice->update(['status' => Invoice::STATUS_DENIED, 'motivo_rejeicao' => "{$cStat} - {$xMotivo}"]);
        } else {
            $invoice->update(['status' => Invoice::STATUS_REJECTED, 'motivo_rejeicao' => "{$cStat} - {$xMotivo}"]);

            // 204: esta chave já foi autorizada numa tentativa anterior cuja
            // resposta se perdeu. Adota o protocolo de lá.
            if ($cStat === self::CSTAT_DUPLICIDADE_MESMA_CHAVE) {
                $this->reconcileSent($invoice->fresh());
            }
        }
    }

    /**
     * Etapa 5, pedido de um Order do sistema. Mantido com essa assinatura
     * (não recebe Invoice direto) pra não mexer nos dois chamadores já
     * existentes/testados em produção (InvoiceController, OrderController)
     * — só delega pro core em cancelInvoice() logo abaixo, que também serve
     * nota órfã trazida da sincronização SEFAZ (sem Order, ver
     * NFeDistribuicaoService/InvoiceController::cancelStandalone()).
     */
    public function cancel(Order $order, string $motivo, bool $foraDoPrazoConfirmado = false): Invoice
    {
        $order->loadMissing('invoice');

        if (! $order->invoice) {
            throw new RuntimeException('Não há uma NF-e autorizada para este pedido.');
        }

        return $this->cancelInvoice($order->invoice, $motivo, $foraDoPrazoConfirmado);
    }

    /**
     * Core do cancelamento (Etapa 5). Funciona tanto pra Invoice ligada a um
     * Order quanto pra nota órfã trazida da SEFAZ, já que nada aqui depende
     * de Order.
     *
     * Prazos de SP (contador, 2026-10-08), ver Invoice::janelaDeCancelamento():
     * - até 24h da autorização: cancela normal;
     * - de 24h a 480h: a SEFAZ aceita se a mercadoria não circulou, com
     *   multa de 1% (mín. 6 UFESPs). Só vai com $foraDoPrazoConfirmado,
     *   que a tela pede junto com o valor estimado da multa;
     * - depois de 480h: não cancela, tem que emitir nota de devolução.
     */
    public function cancelInvoice(Invoice $invoice, string $motivo, bool $foraDoPrazoConfirmado = false): Invoice
    {
        $janela = $invoice->janelaDeCancelamento();

        if ($janela === null) {
            throw new RuntimeException('Não há uma NF-e autorizada para cancelar.');
        }

        if ($janela === Invoice::JANELA_EXPIRADA) {
            throw new RuntimeException('Passou o prazo de 480h para cancelar a NF-e. Registre a devolução (declaração do cliente + NF-e de entrada 1202/2202) na tela da nota.');
        }

        if ($janela === Invoice::JANELA_EXTEMPORANEA && ! $foraDoPrazoConfirmado) {
            throw new RuntimeException('Passou o prazo de 24h para cancelar a NF-e. Até 480h a SEFAZ-SP ainda aceita, se a mercadoria não saiu, mas com multa estimada de R$ '.number_format($invoice->multaCancelamentoExtemporaneo(), 2, ',', '.').'. Cancele pela tela da nota confirmando que a mercadoria não circulou.');
        }

        $certificate = $this->certificateService->load();
        ['request' => $request, 'response' => $response] = $this->webservice->cancelarComEvento($invoice->chave_acesso, $motivo, $invoice->protocolo_autorizacao, $certificate);

        $result = new SimpleXMLElement($response);
        $result->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        $retEvento = $result->xpath('//n:infEvento') ?: $result->xpath('//infEvento');
        $infEvento = $retEvento[0] ?? null;
        $cStat = $infEvento ? (string) $infEvento->cStat : '';

        // 135 = evento registrado; 155 = cancelamento homologado fora de
        // prazo (o que a SEFAZ devolve depois das 24h).
        if (! in_array($cStat, ['135', '155'], true)) {
            throw new RuntimeException('SEFAZ não confirmou o cancelamento: '.($infEvento?->xMotivo ?? 'resposta inesperada'));
        }

        $invoice->update([
            'status' => Invoice::STATUS_CANCELLED,
            'protocolo_cancelamento' => (string) $infEvento->nProt,
            'motivo_cancelamento' => $motivo,
            'cancelada_em' => now(),
            'cancelamento_extemporaneo' => $janela === Invoice::JANELA_EXTEMPORANEA || $cStat === '155',
            'xml_cancelamento_path' => $this->guardarEventoDeCancelamento($invoice, $request, $response),
        ]);

        return $invoice->fresh();
    }

    /** procEventoNFe (evento + retorno da SEFAZ); se não montar, guarda o retorno puro. */
    private function guardarEventoDeCancelamento(Invoice $invoice, string $request, string $response): ?string
    {
        $xml = rescue(fn () => \NFePHP\NFe\Complements::toAuthorize($request, $response), $response, report: false);
        $path = 'invoices/'.($invoice->order_id ?? 'sefaz').'/cancelamento-'.$invoice->chave_acesso.'.xml';

        return rescue(fn () => Storage::disk('local')->put($path, $xml) ? $path : null, null);
    }
}
