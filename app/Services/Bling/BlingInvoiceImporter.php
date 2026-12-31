<?php

namespace App\Services\Bling;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderFulfillmentEvent;
use App\Modules\Checkout\Support\OrderFulfillmentTimeline;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Jobs\SubmitInvoiceToChannelJob;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Notifications\FiscalAlertNotification;
use App\Notifications\WebhookImportFailedNotification;
use App\Services\Bling\Exceptions\BlingException;
use App\Services\NFe\NFeCertificateService;
use App\Services\NFe\NFeDanfeService;
use App\Services\NFe\NFeWebserviceService;
use NFePHP\NFe\Complements;
use SimpleXMLElement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Traz pra dentro do Kazakora a NF-e que o BLING emitiu (pedido explícito
 * 2026-09-02: "o kazakora tem que ter a nota que o bling gerou tbm... deixar
 * disponível pdf e xml").
 *
 * Contexto: desde 02/09 a nota dos pedidos do TikTok Shop é emitida pelo
 * Bling, não por nós (ver services.bling.invoice_issuer_channels e o
 * comentário em GenerateInvoiceJob) — é o único jeito do XML chegar ao
 * TikTok e a etiqueta liberar. Sem este importador, o pedido ficaria sem
 * registro nenhum de nota deste lado: histórico, financeiro e as telas de
 * XML/DANFE apontariam pra nada.
 *
 * O vínculo é o campo `notaFiscal.id` do próprio pedido de venda do Bling
 * (confirmado ao vivo no pedido 26759086886: vem `{"id":0}` enquanto não há
 * nota, e passa a trazer o id quando a nota é gerada). Por isso a
 * sincronização é dirigida pelo PEDIDO, não pelo evento de nota — o webhook
 * `invoice` não diz a qual pedido a nota pertence.
 *
 * Guarda XML e DANFE nos MESMOS caminhos das notas emitidas por nós
 * (invoices/{order}/nfe-{chave}.xml e danfe-{chave}.pdf, disco local), pra
 * as telas e rotas de download existentes funcionarem sem nenhuma exceção
 * pra "nota do Bling". O DANFE é gerado do XML autorizado com o nosso
 * próprio NFeDanfeService — não depende de PDF do Bling.
 */
class BlingInvoiceImporter
{
    /**
     * Situações da NF-e no Bling (a numeração é dele, não da SEFAZ):
     * 1 pendente · 2 cancelada · 3 aguardando recibo · 4 rejeitada
     * 5 autorizada · 6 emitida DANFE · 7 registrada · 8 aguardando
     * protocolo · 9 denegada · 10 consulta situação · 11 bloqueada.
     */
    private const SITUACAO_PARA_STATUS = [
        1 => Invoice::STATUS_PENDING,
        2 => Invoice::STATUS_CANCELLED,
        3 => Invoice::STATUS_SENT,
        4 => Invoice::STATUS_REJECTED,
        5 => Invoice::STATUS_AUTHORIZED,
        6 => Invoice::STATUS_AUTHORIZED,
        7 => Invoice::STATUS_AUTHORIZED,
        8 => Invoice::STATUS_SENT,
        9 => Invoice::STATUS_DENIED,
        10 => Invoice::STATUS_SENT,
        11 => Invoice::STATUS_ERROR,
    ];

    public function __construct(
        private readonly BlingClient $client,
        private readonly BlingOrderService $orders,
        private readonly NFeDanfeService $danfe,
        private readonly OrderFulfillmentTimeline $timeline,
        private readonly NFeCertificateService $certificados,
        private readonly NFeWebserviceService $sefaz,
    ) {
    }

    /**
     * Nunca lança: é chamado de dentro do fluxo de webhook/poll, e falha em
     * trazer a nota não pode derrubar a importação do pedido.
     */
    public function syncForOrder(Order $order): ?Invoice
    {
        try {
            return $this->sync($order);
        } catch (Throwable $exception) {
            Log::warning('bling.invoice.sync_failed', [
                'order_id' => $order->id,
                'external_order_id' => $order->external_order_id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Importação do histórico (2026-10-11): traz a nota do Bling SÓ se ela
     * já estiver autorizada lá. Nunca transmite nada à SEFAZ — rascunho
     * pendente do Bling enviado à toa vira nota duplicada (caso dos 75
     * pedidos do TikTok com nota nossa série 2 e rascunho série 3 no Bling).
     *
     * @return array{situacao: int, nota: ?array<string, mixed>, invoice: ?Invoice}
     */
    public function importarSeAutorizada(Order $order, bool $gravar): array
    {
        if (! $order->external_order_id) {
            return ['situacao' => 0, 'nota' => null, 'invoice' => null];
        }

        $blingOrder = $this->orders->findByOrderNumber($order->external_order_id, $this->orders->lojaIdForChannel((string) $order->origin));
        $nfeId = (int) ($blingOrder['notaFiscal']['id'] ?? 0);
        $nota = $nfeId > 0 ? $this->fetchNota($nfeId) : null;
        $situacao = (int) ($nota['situacao'] ?? 0);

        if (! $nota || ($this->statusDaSituacao($situacao) !== Invoice::STATUS_AUTHORIZED)) {
            return ['situacao' => $situacao, 'nota' => $nota, 'invoice' => null];
        }

        return ['situacao' => $situacao, 'nota' => $nota, 'invoice' => $gravar ? $this->gravarInvoice($order, $nota) : null];
    }

    /**
     * Alinha os itens da NF-e do Bling ao NOSSO cadastro (CFOP, NCM, CEST,
     * origem) por PUT, para a nota passar na conferência e poder ir à SEFAZ
     * (2026-10-11: notas do TikTok com CFOP 6108 e NCM vazio, o Lira mandou
     * usar 6102 — o mesmo CFOP das notas que a KazaKora já emite e a SEFAZ
     * autoriza). Só mexe em nota pendente (1) ou rejeitada (4); nunca em
     * autorizada. Não transmite nada: quem envia é o syncForOrder().
     *
     * @return array{nfe_id: int, situacao: int, numero: ?string, mudancas: list<string>, erro: ?string}
     */
    public function alinharNotaAoCadastro(Order $order, bool $aplicar): array
    {
        $r = ['nfe_id' => 0, 'situacao' => 0, 'numero' => null, 'mudancas' => [], 'erro' => null];

        if ($this->temNotaNossaAutorizada($order)) {
            $r['erro'] = 'pedido já tem NF-e nossa (série 2) autorizada — nota do Bling não é enviada (duplicidade)';

            return $r;
        }

        $blingOrder = $this->orders->findByOrderNumber((string) $order->external_order_id, $this->orders->lojaIdForChannel((string) $order->origin));
        $r['nfe_id'] = $nfeId = (int) ($blingOrder['notaFiscal']['id'] ?? 0);
        $nota = $nfeId > 0 ? $this->fetchNota($nfeId) : null;

        if (! $nota) {
            $r['erro'] = 'pedido sem nota no Bling';

            return $r;
        }

        $r['situacao'] = (int) ($nota['situacao'] ?? 0);
        $r['numero'] = ($nota['serie'] ?? '?').'-'.($nota['numero'] ?? '?');

        if (! in_array($r['situacao'], [1, 4], true)) {
            $r['erro'] = "nota na situação {$r['situacao']} — só pendente (1) ou rejeitada (4) pode ser alterada";

            return $r;
        }

        $interestadual = $this->interestadual($order, $nota);

        foreach ($nota['itens'] ?? [] as $i => $item) {
            $codigo = (string) ($item['codigo'] ?? '');
            $fiscal = $this->fiscalDoItem($order, $codigo);

            if (! $fiscal || ! $fiscal->ncm) {
                $r['erro'] = "item {$codigo} sem NCM no nosso cadastro — não dá para alinhar";

                return $r;
            }

            $cfop = (string) ($interestadual ? $fiscal->cfop_outros_estados : $fiscal->cfop);
            $ncm = preg_replace('/\D/', '', (string) $fiscal->ncm);
            $ncmBling = substr($ncm, 0, 4).'.'.substr($ncm, 4, 2).'.'.substr($ncm, 6, 2);
            $novo = ['cfop' => $cfop, 'classificacaoFiscal' => $ncmBling, 'origem' => (int) $fiscal->origem];
            if ($fiscal->cest) {
                $novo['cest'] = (string) $fiscal->cest;
            }

            foreach ($novo as $campo => $valor) {
                $atual = (string) ($item[$campo] ?? '');
                $comparavel = $campo === 'classificacaoFiscal' ? preg_replace('/\D/', '', $atual) : $atual;
                $esperado = $campo === 'classificacaoFiscal' ? $ncm : (string) $valor;
                if ($comparavel !== $esperado) {
                    $r['mudancas'][] = "{$codigo} {$campo}: ".($atual === '' ? 'vazio' : $atual)." → {$valor}";
                    $nota['itens'][$i][$campo] = $valor;
                }
            }
        }

        // Nota sai pelo VALOR QUE O CLIENTE PAGOU (regra do Lira, 2026-10-11:
        // cupom/subsídio da plataforma abate a nota e reduz o imposto). O
        // Bling devolve os itens pelo preço cheio e as parcelas pelo valor
        // pago; sem ajustar os itens, o PUT é recusado ("total das parcelas
        // difere do total da nota"). Reparte o pago entre os itens na
        // proporção do preço cheio; o último item fica com o arredondamento.
        $pago = round(array_sum(array_map(fn ($p) => (float) ($p['valor'] ?? 0), $nota['parcelas'] ?? [])) - (float) ($nota['valorFrete'] ?? 0), 2);
        $cheio = round(array_sum(array_map(fn ($i) => (float) ($i['valorTotal'] ?? 0), $nota['itens'] ?? [])), 2);

        if ($pago > 0 && $cheio > 0 && abs($cheio - $pago) >= 0.01) {
            $resto = $pago;
            $ultimo = array_key_last($nota['itens']);
            foreach ($nota['itens'] as $i => $item) {
                $total = $i === $ultimo ? round($resto, 2) : round((float) $item['valorTotal'] * $pago / $cheio, 2);
                $resto -= $total;
                $qtd = max(1, (float) ($item['quantidade'] ?? 1));
                $nota['itens'][$i]['valor'] = round($total / $qtd, 4);
                $nota['itens'][$i]['valorTotal'] = $total;
            }
            $r['mudancas'][] = sprintf('valor dos itens: R$ %s (preço cheio) → R$ %s (valor pago)', number_format($cheio, 2, ',', '.'), number_format($pago, 2, ',', '.'));
        }

        // O Bling RECALCULA o CFOP pela natureza de operação ao salvar: com
        // "Venda de mercadoria a não contribuinte" o 6102 volta a 6108. A
        // natureza "Venda de mercadoria" é a que gera 5102/6102.
        $natureza = (int) config('services.bling.natureza_venda_id');
        if ($natureza > 0 && (int) ($nota['naturezaOperacao']['id'] ?? 0) !== $natureza) {
            $r['mudancas'][] = 'natureza de operação: '.($nota['naturezaOperacao']['id'] ?? '?')." → {$natureza}";
            $nota['naturezaOperacao'] = ['id' => $natureza];
        }

        if ($aplicar && $r['mudancas'] !== []) {
            $corpo = array_diff_key($nota, array_flip(['id', 'situacao', 'chaveAcesso', 'xml', 'linkDanfe', 'linkPDF']));

            try {
                $this->client->put("nfe/{$nfeId}", $corpo);
            } catch (Throwable $e) {
                $r['erro'] = 'PUT recusado pelo Bling: '.mb_substr($e->getMessage(), 0, 300);

                return $r;
            }

            $this->timeline->record($order, OrderFulfillmentEvent::STEP_INVOICE_ISSUED, OrderFulfillmentEvent::STATUS_SUCCESS,
                'Nota do Bling alinhada ao cadastro: '.implode('; ', $r['mudancas']));
        }

        return $r;
    }

    public function statusDaSituacao(int $situacao): string
    {
        return self::SITUACAO_PARA_STATUS[$situacao] ?? Invoice::STATUS_PENDING;
    }

    private function sync(Order $order): ?Invoice
    {
        if (! $order->external_order_id) {
            return null;
        }

        $blingOrder = $this->orders->findByOrderNumber($order->external_order_id, $this->orders->lojaIdForChannel((string) $order->origin));
        $nfeId = (int) ($blingOrder['notaFiscal']['id'] ?? 0);

        // 0 = pedido ainda sem nota no Bling. Não é erro: a emissão lá é
        // assíncrona, e o próximo evento/varredura tenta de novo.
        if ($nfeId <= 0) {
            return null;
        }

        $nota = $this->fetchNota($nfeId);

        if ($nota === null) {
            return null;
        }

        // Pedido com a NF-e emitida pelo próprio TikTok (série 6, registrada
        // por nfe:nota-do-canal): a nota do Bling não sobrescreve nem é
        // transmitida (2026-11-03, #3779 com 3-655 do Bling em dobro com a
        // 6-568 do TikTok).
        $registrada = $order->invoice()->first();

        if ($registrada?->emitida_por === Invoice::EMITIDA_TIKTOK) {
            return $this->manterNotaDoCanal($order, $registrada, $nfeId, $nota);
        }

        // Nota gerada pelo Bling nasce PENDENTE (situação 1) — ele gera a
        // partir do pedido, mas não envia à SEFAZ. Sem esse envio não há
        // chave de acesso, não há XML, o TikTok não recebe nada e a
        // etiqueta nunca libera. Ver services.bling.auto_send_nfe pro
        // porquê de isso ser uma decisão explícita e não o padrão.
        // TRAVA DE DUPLICIDADE (2026-10-11): pedido que já tem NF-e NOSSA
        // autorizada (XML guardado) não recebe nota do Bling — nem envio,
        // nem sobrescrever o registro (foi isso que gerou 35 notas em
        // dobro: o registro local tinha virado a série 3 do Bling).
        if ($this->temNotaNossaAutorizada($order)) {
            return $order->invoice;
        }

        if ($this->situacaoSemRetorno($nota)) {
            // Já conferida antes: o Bling continua na situação 0, mas aqui a
            // nota já tem o protocolo da SEFAZ (e o XML, quando deu para
            // montar). Regravar com a situação dele apagaria isso.
            $registrada = $order->invoice()->first();

            if ($registrada?->protocolo_autorizacao
                && $registrada->chave_acesso === preg_replace('/\D/', '', (string) $nota['chaveAcesso'])) {
                return $registrada;
            }

            return $this->recuperarAutorizacaoPerdida($order, $nfeId, $nota) ?? $this->gravarInvoice($order, $nota);
        }

        if ($this->deveTransmitir($nfeId, $nota) && ! $this->tiktokJaEmitiu($order)) {
            $divergencias = $this->conferirContraNossoCadastro($order, $nota);

            // Correção automática (2026-10-11): nota de venda com valor, sem
            // nota nossa série 2 no pedido → alinha ao cadastro (natureza
            // Venda de mercadoria, CFOP 5102/6102, NCM) e confere de novo.
            if ($divergencias !== [] && (float) $order->total > 0 && (int) $order->invoice?->serie !== 2) {
                $r = $this->alinharNotaAoCadastro($order, true);
                $nota = $this->fetchNota($nfeId) ?? $nota;
                $divergencias = $r['erro'] ? [...$divergencias, $r['erro']] : $this->conferirContraNossoCadastro($order, $nota);
            }

            if ($divergencias !== []) {
                $this->registrarDivergencia($order, $divergencias);

                return $this->gravarInvoice($order, $nota);
            }

            $nota = $this->transmitirUmaVez($order, $nfeId, $nota);
        }

        return $this->gravarInvoice($order, $nota);
    }

    /**
     * BUG REAL 2026-10-13 a 21 (10 pedidos do TikTok, entre eles #3325): a
     * mesma nota ia ao /enviar mais de uma vez (webhook, webhook reentregue
     * e a varredura de 5 min rodam juntos, e situação 1 sempre transmitia).
     * A 1ª autorizava na SEFAZ, mas o Bling ficava sem o retorno, continuava
     * em 1, e o envio seguinte REGERAVA o XML (dhEmi novo, mesma chave): a
     * SEFAZ recusava como duplicidade e a nota parava na situação 0, com o
     * XML guardado diferente do autorizado. Em #3074 os dois envios saíram
     * com 1 s de diferença; em #3325 o 3º envio foi da varredura das 12:05.
     *
     * Por isso: trava por nota (um envio por vez), relê a nota dentro da
     * trava e, se ela já tem chave, pergunta à SEFAZ antes. Já autorizada
     * lá = não envia nunca mais.
     *
     * @param  array<string, mixed>  $nota
     * @return array<string, mixed>
     */
    private function transmitirUmaVez(Order $order, int $nfeId, array $nota): array
    {
        $trava = Cache::lock("bling.invoice.enviar.{$nfeId}", 180);

        if (! $trava->get()) {
            return $nota;
        }

        try {
            $nota = $this->fetchNota($nfeId) ?? $nota;

            if (! $this->deveTransmitir($nfeId, $nota)) {
                return $nota;
            }

            $naSefaz = $this->cStatNaSefaz($nota);

            // null = não deu para perguntar (SEFAZ fora): melhor esperar a
            // próxima rodada do que arriscar a duplicidade.
            if ($naSefaz === null || in_array($naSefaz, ['100', '150'], true)) {
                Log::warning('bling.invoice.envio_evitado', ['order_id' => $order->id, 'nfe_id' => $nfeId, 'cStat' => $naSefaz]);

                return $nota;
            }

            Cache::put($this->chaveDaUltimaTentativa($nfeId), $this->impressaoDosItens($nota), now()->addDays(30));

            return $this->enviarParaSefaz($nfeId) ?? $nota;
        } finally {
            $trava->release();
        }
    }

    /**
     * cStat da chave na SEFAZ ('' quando a nota ainda não tem chave, null
     * quando a consulta falhou).
     *
     * @param  array<string, mixed>  $nota
     */
    private function cStatNaSefaz(array $nota): ?string
    {
        $chave = preg_replace('/\D/', '', (string) ($nota['chaveAcesso'] ?? ''));

        if (strlen($chave) !== 44) {
            return '';
        }

        try {
            $retorno = new SimpleXMLElement($this->sefaz->consultarChave($chave, $this->certificados->load()));
        } catch (Throwable $exception) {
            Log::warning('bling.invoice.consulta_sefaz_falhou', ['chave' => $chave, 'error' => $exception->getMessage()]);

            return null;
        }

        $retorno->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        return (string) ($retorno->xpath('//n:protNFe/n:infProt/n:cStat')[0] ?? $retorno->xpath('//n:retConsSitNFe/n:cStat')[0] ?? '');
    }


    /**
     * Situação 1 (pendente) sempre transmite. Situação 4 (REJEITADA) só
     * transmite de novo quando o conteúdo fiscal dos itens MUDOU desde a
     * última tentativa.
     *
     * Achado ao vivo 2026-09-02 (nota nº 2, pedido #1216): depois de a
     * SEFAZ rejeitar por CFOP inválido pra MEI, corrigir o CFOP no Bling
     * não bastava — a nota ficava parada em rejeitada porque nada
     * retransmitia. Retransmitir sempre também é ruim: rejeição que a
     * nossa conferência não enxerga (certificado, cadastro do emitente)
     * viraria uma tentativa a cada 5 minutos, pra sempre, com o mesmo
     * erro. Comparar a impressão dos itens resolve os dois: mexeu no
     * dado, tenta de novo; não mexeu, espera alguém mexer.
     *
     * @param  array<string, mixed>  $nota
     */
    /**
     * Olha os XMLs AUTORIZADOS guardados do pedido, não o registro (que pode
     * ter sido sobrescrito): alguma NF-e série 2 (a nossa) com cStat 100?
     */
    /** Libera um novo envio de nota rejeitada mesmo sem mudança nos itens (reenvio manual). */
    public function esquecerUltimaTentativa(Order $order): void
    {
        $blingOrder = $this->orders->findByOrderNumber((string) $order->external_order_id, $this->orders->lojaIdForChannel((string) $order->origin));
        $nfeId = (int) ($blingOrder['notaFiscal']['id'] ?? 0);

        if ($nfeId > 0) {
            Cache::forget($this->chaveDaUltimaTentativa($nfeId));
        }
    }

    /**
     * O pedido já tem a nota do TikTok. Nota do Bling cancelada vai para o
     * histórico (chave, número, XML); nota do Bling ainda viva é nota em
     * dobro: não envia, não grava e avisa uma vez.
     *
     * @param  array<string, mixed>  $nota
     */
    private function manterNotaDoCanal(Order $order, Invoice $doCanal, int $nfeId, array $nota): Invoice
    {
        $chave = preg_replace('/\D/', '', (string) ($nota['chaveAcesso'] ?? ''));
        $situacao = (int) ($nota['situacao'] ?? 0);

        // Já cancelada e no histórico: o Bling pode seguir dizendo
        // "autorizada" quando o cancelamento foi feito direto na SEFAZ (#3779,
        // 3-655 cancelada pelo KZ com o Bling em funcionalidades reduzidas).
        $jaNoHistorico = $chave !== '' && OrderFulfillmentEvent::query()
            ->where('order_id', $order->id)
            ->where('step', OrderFulfillmentEvent::STEP_INVOICE_CANCELLED)
            ->where('context->chave', $chave)
            ->exists();

        if ($chave === $doCanal->chave_acesso || $jaNoHistorico) {
            return $doCanal;
        }

        if ($this->statusDaSituacao($situacao) === Invoice::STATUS_CANCELLED && $chave !== '') {
            app(\App\Modules\Fiscal\Services\HistoricoDeNotas::class)->registrar($order, [
                'plataforma' => 'Bling',
                'serie' => isset($nota['serie']) ? (int) $nota['serie'] : null,
                'numero' => isset($nota['numero']) ? (int) $nota['numero'] : null,
                'chave' => $chave,
                'valor' => isset($nota['valorNota']) ? (float) $nota['valorNota'] : null,
                'xml_path' => null,
            ]);

            return $doCanal;
        }

        if (Cache::add("bling.invoice.dobro_canal.{$nfeId}", true, now()->addDay())) {
            $mensagem = 'Nota do Bling '.($nota['serie'] ?? '?').'-'.($nota['numero'] ?? '?')." (situação {$situacao}) NÃO enviada nem gravada: o pedido já tem a NF-e {$doCanal->serie}-{$doCanal->numero} emitida pelo TikTok. Cancelar ou excluir a do Bling para não duplicar.";

            Log::warning('bling.invoice.dobro_com_nota_do_canal', ['order_id' => $order->id, 'nfe_id' => $nfeId, 'situacao' => $situacao]);
            $this->timeline->record($order, OrderFulfillmentEvent::STEP_INVOICE_ISSUED, OrderFulfillmentEvent::STATUS_FAILED, $mensagem);

            $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

            if ($admins->isNotEmpty()) {
                rescue(fn () => Notification::send($admins, new FiscalAlertNotification("Pedido #{$order->id}: {$mensagem}")), report: false);
            }
        }

        return $doCanal;
    }

    /** XML da nota pela chave, direto do Bling (histórico de nota cancelada). */
    public function baixarXml(string $chave): ?string
    {
        return $this->fetchXml($chave);
    }

    public function temNotaNossaAutorizada(Order $order): bool
    {
        $disco = Storage::disk('local');

        foreach ($disco->files("invoices/{$order->id}") as $arquivo) {
            // Chave: posições 23-25 = série. Série 2 = emitida pela KazaKora.
            if (preg_match('/nfe-\d{22}002\d{19}\.xml$/', $arquivo) && str_contains((string) $disco->get($arquivo), '<cStat>100</cStat>')) {
                return true;
            }
        }

        return false;
    }

    private function deveTransmitir(int $nfeId, array $nota): bool
    {
        if (! config('services.bling.auto_send_nfe')) {
            return false;
        }

        $situacao = (int) ($nota['situacao'] ?? 0);

        if ($situacao === 1) {
            return true;
        }

        if ($situacao !== 4) {
            return false;
        }

        return Cache::get($this->chaveDaUltimaTentativa($nfeId)) !== $this->impressaoDosItens($nota);
    }

    /**
     * BUG REAL 2026-10-21 (pedido #3325, nº 556): o POST /enviar estourou os
     * 20 s às 11:58 e 11:59, a SEFAZ AUTORIZOU às 11:59:32, mas o Bling
     * ficou sem o retorno e a nota parou na situação 0 (fora da lista dele),
     * com chave e sem protocolo. Aqui ela virava "pendente" para sempre: não
     * retransmite (só 1 e 4), ninguém consulta a SEFAZ, nada avisa. Eram 10
     * pedidos do TikTok assim desde 13/10, todos autorizados na SEFAZ.
     *
     * Situação desconhecida com chave: consulta já. Aguardando recibo /
     * protocolo / consulta (3, 8, 10): só depois de 15 min, o Bling costuma
     * resolver sozinho antes disso.
     *
     * @param  array<string, mixed>  $nota
     */
    private function situacaoSemRetorno(array $nota): bool
    {
        if (strlen(preg_replace('/\D/', '', (string) ($nota['chaveAcesso'] ?? ''))) !== 44) {
            return false;
        }

        $situacao = (int) ($nota['situacao'] ?? 0);

        if (! array_key_exists($situacao, self::SITUACAO_PARA_STATUS)) {
            return true;
        }

        if (! in_array($situacao, [3, 8, 10], true)) {
            return false;
        }

        $emissao = (string) ($nota['dataEmissao'] ?? '');

        return $emissao !== '' && now()->diffInMinutes($emissao, true) >= 15;
    }

    /**
     * Pergunta à SEFAZ pela chave. Autorizada: junta o XML assinado que o
     * Bling guardou com o protocolo da consulta (o mesmo nfeProc que a nossa
     * emissão grava) e registra a nota como autorizada. Nunca transmite
     * nada: reenviar uma nota já autorizada é o caminho da duplicidade.
     *
     * @param  array<string, mixed>  $nota
     */
    private function recuperarAutorizacaoPerdida(Order $order, int $nfeId, array $nota): ?Invoice
    {
        // Uma consulta a cada 15 min por nota: a varredura passa de 5 em 5.
        if (! Cache::add("bling.invoice.consulta_sefaz.{$nfeId}", true, now()->addMinutes(15))) {
            return null;
        }

        $chave = preg_replace('/\D/', '', (string) $nota['chaveAcesso']);

        try {
            $resposta = $this->sefaz->consultarChave($chave, $this->certificados->load());
            $retorno = new SimpleXMLElement($resposta);
        } catch (Throwable $exception) {
            Log::warning('bling.invoice.consulta_sefaz_falhou', ['order_id' => $order->id, 'chave' => $chave, 'error' => $exception->getMessage()]);

            return null;
        }

        $retorno->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        $infProt = $retorno->xpath('//n:protNFe/n:infProt')[0] ?? null;
        $cStat = (string) ($infProt?->cStat ?? $retorno->xpath('//n:retConsSitNFe/n:cStat')[0] ?? '');

        if (! in_array($cStat, ['100', '150'], true)) {
            $this->avisarNotaSemRetorno($order, $nfeId, $nota, $cStat);

            return null;
        }

        $assinado = $this->resolveConteudo($nota['xml'] ?? null);

        if ($assinado === null || ! str_contains($assinado, '<Signature')) {
            $this->avisarNotaSemRetorno($order, $nfeId, $nota, "{$cStat}, mas o Bling não entregou o XML assinado");

            return null;
        }

        // O Bling devolve um nfeProc sem protNFe; o protocolo entra na NFe.
        // A biblioteca só junta se o DigestValue do XML for o do protocolo:
        // nos 10 casos de out/2026 o Bling tinha regerado o XML depois da
        // autorização (dhEmi posterior), e aí ele NÃO é o documento fiscal.
        try {
            $nfeProc = str_contains($assinado, '<protNFe') ? $assinado : Complements::toAuthorize($this->somenteNFe($assinado), $resposta);
        } catch (Throwable $exception) {
            Log::warning('bling.invoice.protocolo_nao_anexado', ['order_id' => $order->id, 'chave' => $chave, 'error' => $exception->getMessage()]);

            $invoice = $this->gravarInvoice($order, $nota);
            $invoice->update([
                'protocolo_autorizacao' => (string) $infProt->nProt,
                'motivo_rejeicao' => "Autorizada na SEFAZ (protocolo {$infProt->nProt}), mas o XML que o Bling guardou foi regerado depois e não é o autorizado. Pedir ao Bling o XML original; não reenviar.",
            ]);
            $this->avisarNotaSemRetorno($order, $nfeId, $nota, "{$cStat} (autorizada), mas o XML do Bling não é o autorizado");

            return $invoice->fresh();
        }

        // linkPDF fora: o DANFE do Bling dessa nota não tem protocolo; o
        // nosso sai do nfeProc montado aqui.
        $invoice = $this->gravarInvoice($order, ['situacao' => 5, 'xml' => $nfeProc, 'linkPDF' => null] + $nota);

        $invoice->update([
            'protocolo_autorizacao' => (string) $infProt->nProt,
            'autorizada_em' => rescue(fn () => \Illuminate\Support\Carbon::parse((string) $infProt->dhRecbto)->timezone(config('app.timezone')), now(), false),
        ]);

        Log::warning('bling.invoice.autorizacao_recuperada_da_sefaz', [
            'order_id' => $order->id, 'nfe_id' => $nfeId, 'situacao_bling' => $nota['situacao'] ?? null, 'protocolo' => (string) $infProt->nProt,
        ]);

        $this->timeline->record(
            $order,
            OrderFulfillmentEvent::STEP_INVOICE_ISSUED,
            OrderFulfillmentEvent::STATUS_SUCCESS,
            "Autorização da NF-e nº {$invoice->numero} conferida direto na SEFAZ (protocolo {$infProt->nProt}): o Bling ficou sem o retorno e a nota parou lá na situação ".($nota['situacao'] ?? '?').'.',
        );

        return $invoice->fresh();
    }

    private function somenteNFe(string $xml): string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $nfe = $dom->getElementsByTagName('NFe')->item(0);

        return $nfe ? $dom->saveXML($nfe) : $xml;
    }

    /**
     * Nota com chave, sem retorno no Bling e não importável: SEFAZ sem a
     * nota (217) ou autorizada com XML regerado no Bling. Precisa de gente
     * olhando no Bling. Avisa uma vez.
     *
     * @param  array<string, mixed>  $nota
     */
    private function avisarNotaSemRetorno(Order $order, int $nfeId, array $nota, string $cStat): void
    {
        Log::warning('bling.invoice.sem_retorno', ['order_id' => $order->id, 'nfe_id' => $nfeId, 'situacao_bling' => $nota['situacao'] ?? null, 'cStat' => $cStat]);

        if (! Cache::add("bling.invoice.aviso_sem_retorno.{$nfeId}", true, now()->addDays(7))) {
            return;
        }

        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

        if ($admins->isNotEmpty()) {
            rescue(fn () => Notification::send($admins, new FiscalAlertNotification(
                "Pedido #{$order->id}: a NF-e nº ".($nota['numero'] ?? '?').' está parada no Bling (situação '.($nota['situacao'] ?? '?').") e a SEFAZ respondeu {$cStat}. Conferir no Bling antes de reenviar, para não duplicar.",
            )), report: false);
        }
    }

    /**
     * O que importa pra decidir "mudou o suficiente pra tentar de novo":
     * os campos que a SEFAZ recusa.
     *
     * Série e número entram junto com os itens — achado na rejeição 539
     * (duplicidade de NF-e) do pedido #1216: o conserto ali NÃO é no item,
     * é trocar a série/numeração da nota, e com a impressão olhando só os
     * itens a retransmissão nunca aconteceria depois do conserto.
     *
     * @param  array<string, mixed>  $nota
     */
    private function impressaoDosItens(array $nota): string
    {
        $itens = collect($nota['itens'] ?? [])
            ->map(fn ($item) => ($item['codigo'] ?? '').':'.($item['cfop'] ?? '').':'.($item['classificacaoFiscal'] ?? '').':'.($item['valor'] ?? ''))
            ->implode('|');

        return 'serie'.($nota['serie'] ?? '').'-num'.($nota['numero'] ?? '').'|'.$itens;
    }

    private function chaveDaUltimaTentativa(int $nfeId): string
    {
        return "bling.invoice.ultima_transmissao.{$nfeId}";
    }

    /**
     * Confere a nota que o BLING montou contra o dado fiscal do NOSSO
     * catálogo, ANTES de mandar pra SEFAZ.
     *
     * BUG REAL 2026-09-02 (nota nº 2, pedido #1216): o Bling montou a nota
     * com CFOP 6108 numa venda interestadual, e o emitente é MEI — a SEFAZ
     * recusou com "337 - CFOP inválido para emitente MEI (CRT 4)". O CFOP
     * certo (6102) já estava cadastrado aqui em product_fiscal_data o
     * tempo todo; ninguém conferiu antes de transmitir. Rejeição da SEFAZ
     * queima tempo, exige conserto manual nota a nota e só é descoberta
     * quando alguém vai olhar — o barato é comparar antes.
     *
     * @param  array<string, mixed>  $nota
     * @return array<int, string>
     */
    /**
     * Interestadual pela UF de destino DA NOTA (o que vai para a SEFAZ), não
     * pela do pedido: 2026-10-11, #2754 estava BA aqui e a nota ia para
     * Presidente Prudente/SP — CFOP 6102 em nota para SP não sai.
     */
    private function interestadual(Order $order, array $nota): bool
    {
        $ufEmitente = (string) Company::query()->value('state');
        $ufDestino = (string) ($nota['contato']['endereco']['uf'] ?? '') ?: (string) $order->shipping_state;

        return $ufEmitente !== '' && strcasecmp($ufDestino, $ufEmitente) !== 0;
    }

    /**
     * Dados fiscais do item da nota. O cadastro guarda um código por produto
     * e canal, mas o TikTok manda um código por variação: a máquina de algodão
     * doce sai como MAQ-ALGODÃODOCE-120V e -220V (2026-12-31, 7 pedidos sem
     * nota, NCM vazio). Sem o código no cadastro, vale o produto já ligado ao
     * item do pedido; se o item está solto, o das outras vendas do mesmo
     * anúncio, desde que todas apontem para um produto só.
     */
    private function fiscalDoItem(Order $order, string $codigo): ?\App\Modules\Fiscal\Models\ProductFiscalData
    {
        if ($codigo === '') {
            return null;
        }

        $fiscal = ProductChannelListing::query()->where('channel', $order->origin)->where('external_id', $codigo)->with('product.fiscalData')->first()?->product?->fiscalData
            ?? \App\Modules\Catalog\Models\Product::query()->where('sku', $codigo)->with('fiscalData')->first()?->fiscalData;

        if ($fiscal?->ncm) {
            return $fiscal;
        }

        $itens = $order->items()->where('external_item_id', $codigo)->get();
        $produtos = $itens->pluck('product_id')->filter()->unique();

        if ($produtos->isEmpty() && $itens->isNotEmpty()) {
            $produtos = \App\Modules\Checkout\Models\OrderItem::query()
                ->whereIn('product_name', $itens->pluck('product_name')->filter()->unique())
                ->whereNotNull('product_id')
                ->whereHas('order', fn ($q) => $q->where('origin', $order->origin))
                ->distinct()->pluck('product_id');
        }

        return $produtos->count() === 1
            ? \App\Modules\Catalog\Models\Product::query()->with('fiscalData')->find($produtos->first())?->fiscalData ?? $fiscal
            : $fiscal;
    }

    /**
     * O TikTok só libera a etiqueta com nota autorizada. Etiqueta já baixada
     * e nota do Bling ainda parada = a nota saiu pelo próprio TikTok (série 6):
     * transmitir a do Bling seria nota em dobro (2026-12-31, #6521, 3-1300 em
     * dobro com a 6-589).
     */
    private function tiktokJaEmitiu(Order $order): bool
    {
        return $order->origin === Order::ORIGIN_TIKTOK_SHOP
            && \App\Modules\Marketplace\Models\ChannelShipment::query()->where('order_id', $order->id)->whereNotNull('label_path')->exists();
    }

    private function conferirContraNossoCadastro(Order $order, array $nota): array
    {
        $interestadual = $this->interestadual($order, $nota);
        $divergencias = [];

        foreach (($nota['itens'] ?? []) as $item) {
            $codigo = (string) ($item['codigo'] ?? '');
            $fiscal = $this->fiscalDoItem($order, $codigo);

            if (! $fiscal) {
                continue;
            }

            $cfopEsperado = $interestadual ? $fiscal->cfop_outros_estados : $fiscal->cfop;
            $cfopNota = (string) ($item['cfop'] ?? '');

            if ($cfopEsperado && $cfopNota !== (string) $cfopEsperado) {
                $divergencias[] = "item {$codigo}: CFOP {$cfopNota} na nota do Bling, {$cfopEsperado} no nosso cadastro";
            }

            $ncmNota = preg_replace('/\D/', '', (string) ($item['classificacaoFiscal'] ?? ''));
            $ncmNosso = preg_replace('/\D/', '', (string) $fiscal->ncm);

            if ($ncmNosso !== '' && $ncmNota !== $ncmNosso) {
                $divergencias[] = "item {$codigo}: NCM ".($ncmNota ?: 'vazio')." na nota do Bling, {$ncmNosso} no nosso cadastro";
            }
        }

        return $divergencias;
    }

    /**
     * @param  array<int, string>  $divergencias
     */
    private function registrarDivergencia(Order $order, array $divergencias): void
    {
        $mensagem = 'Nota do Bling NÃO enviada à SEFAZ — divergência fiscal: '.implode('; ', $divergencias);

        // A varredura roda a cada 5 min: sem isto, a MESMA divergência virava
        // um alerta novo por admin a cada volta (2026-10-11: 432 alertas por
        // hora para 9 pedidos). Avisa uma vez por pedido + mensagem a cada
        // 24h; se a divergência mudar, avisa de novo na hora.
        $chave = 'bling.invoice.divergencia_avisada.'.$order->id.'.'.md5($mensagem);

        if (! Cache::add($chave, true, now()->addDay())) {
            return;
        }

        Log::warning('bling.invoice.fiscal_mismatch', ['order_id' => $order->id, 'divergencias' => $divergencias]);

        $this->timeline->record($order, OrderFulfillmentEvent::STEP_INVOICE_ISSUED, OrderFulfillmentEvent::STATUS_FAILED, $mensagem);

        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

        if ($admins->isNotEmpty()) {
            Notification::send($admins, new WebhookImportFailedNotification($order->origin, $order->external_order_id, $mensagem));
        }
    }

    /**
     * @param  array<string, mixed>  $nota
     */
    private function gravarInvoice(Order $order, array $nota): Invoice
    {
        $situacao = (int) ($nota['situacao'] ?? 0);
        $chave = preg_replace('/\D/', '', (string) ($nota['chaveAcesso'] ?? ''));
        $status = self::SITUACAO_PARA_STATUS[$situacao] ?? Invoice::STATUS_PENDING;

        $invoice = Invoice::query()->firstOrNew(['order_id' => $order->id]);

        // BUG REAL 2026-09-07 (pedido #1604, "a nota da Amanda não saiu"):
        // esta linha renumerava nota que o NOSSO sistema já tinha emitido e
        // a SEFAZ já tinha autorizado. O #1603 saiu autorizado como série 2
        // nº 2037 e virou "série 3 nº 119" aqui — a numeração do Bling, não
        // a fiscal. Com o 2037 fora do alcance do contador, o pedido
        // seguinte reservou 2037 de novo e levou rejeição 539 (duplicidade);
        // como a Shopee só libera o envio depois da nota, a etiqueta nunca
        // saiu.
        //
        // Nota já AUTORIZADA é fato consumado na SEFAZ: o Bling pode
        // reportar o que quiser sobre ela, mas série, número e chave são os
        // que foram autorizados. Só o que o Bling sabe melhor (situação,
        // documentos) continua sendo atualizado.
        $jaAutorizadaPorNos = $invoice->exists && $invoice->status === Invoice::STATUS_AUTHORIZED;

        // Nota cancelada por nós direto na SEFAZ (botão do admin ou
        // nfe:cancelar-pedidos-cancelados, 2026-10-26): o Bling não fica
        // sabendo e segue dizendo "autorizada". Cancelamento na SEFAZ é
        // fato consumado; o Bling não ressuscita a nota.
        if ($invoice->exists && $invoice->status === Invoice::STATUS_CANCELLED && filled($invoice->protocolo_cancelamento)
            && ($chave === '' || $chave === $invoice->chave_acesso)) {
            $status = Invoice::STATUS_CANCELLED;
        }

        $invoice->fill([
            'origem' => Invoice::ORIGEM_PEDIDO,
            'status' => $status,
            'ambiente' => Invoice::AMBIENTE_PRODUCAO,
            'serie' => $jaAutorizadaPorNos ? $invoice->serie : (isset($nota['serie']) ? (int) $nota['serie'] : $invoice->serie),
            'numero' => $jaAutorizadaPorNos ? $invoice->numero : (isset($nota['numero']) ? (int) $nota['numero'] : $invoice->numero),
            'valor_total' => $nota['valorNota'] ?? $nota['valor'] ?? $order->total,
            'chave_acesso' => $jaAutorizadaPorNos ? $invoice->chave_acesso : ($chave ?: $invoice->chave_acesso),
            'motivo_rejeicao' => $status === Invoice::STATUS_REJECTED ? ($nota['observacoes'] ?? 'Rejeitada no Bling — ver detalhe lá.') : null,
        ]);

        if ($jaAutorizadaPorNos) {
            Log::info('bling.invoice.numeracao_preservada', [
                'order_id' => $order->id,
                'nosso' => "s{$invoice->serie}/n{$invoice->numero}",
                'bling_queria' => 's'.($nota['serie'] ?? '?').'/n'.($nota['numero'] ?? '?'),
            ]);
        }

        $acabouDeAutorizar = $status === Invoice::STATUS_AUTHORIZED && ! $jaAutorizadaPorNos && $invoice->getOriginal('status') !== Invoice::STATUS_AUTHORIZED;

        if ($status === Invoice::STATUS_AUTHORIZED && ! $invoice->autorizada_em) {
            $invoice->autorizada_em = now();
        }

        $invoice->save();

        // Amazon: nota autorizada com chave é o gatilho da pré-postagem dos
        // Correios (ver CorreiosAutoShipping) — passa pelo mesmo caminho da
        // nota emitida por nós (GenerateInvoiceJob -> envio ao canal ->
        // confirmação de envio).
        if ($acabouDeAutorizar && $order->origin === Order::ORIGIN_AMAZON) {
            SubmitInvoiceToChannelJob::dispatch($order->id)->afterCommit();
        }

        if ($status === Invoice::STATUS_AUTHORIZED) {
            $this->storeDocuments($invoice, $chave, $nota);
        }

        $this->timeline->record(
            $order,
            OrderFulfillmentEvent::STEP_INVOICE_ISSUED,
            $status === Invoice::STATUS_AUTHORIZED ? OrderFulfillmentEvent::STATUS_SUCCESS : OrderFulfillmentEvent::STATUS_FAILED,
            "NF-e emitida pelo Bling (situação {$situacao}), nº {$invoice->numero}".($chave !== '' ? ", chave {$chave}" : ''),
        );

        return $invoice;
    }

    /**
     * POST /nfe/{id}/enviar — o que efetivamente emite na SEFAZ. Devolve a
     * nota reconsultada (já com situação/chave novas) ou null se o envio
     * falhar; nunca lança, porque isto roda dentro do fluxo do webhook.
     *
     * @return array<string, mixed>|null
     */
    private function enviarParaSefaz(int $nfeId): ?array
    {
        try {
            $this->client->post("nfe/{$nfeId}/enviar");
        } catch (BlingException $exception) {
            Log::warning('bling.invoice.send_failed', [
                'nfe_id' => $nfeId,
                'error' => $exception->getMessage(),
                'resposta' => $exception->context ?? null,
            ]);

            return null;
        } catch (Throwable $exception) {
            // Tempo esgotado (#3325, 2026-10-21): o Bling segue transmitindo
            // depois que a conexão cai. Relê a nota em vez de abortar a
            // sincronização sem registrar nada.
            Log::warning('bling.invoice.send_timeout', ['nfe_id' => $nfeId, 'error' => $exception->getMessage()]);
        }

        Log::info('bling.invoice.sent_to_sefaz', ['nfe_id' => $nfeId]);

        return $this->fetchNota($nfeId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchNota(int $nfeId): ?array
    {
        try {
            $resposta = $this->client->get("nfe/{$nfeId}");
        } catch (BlingException $exception) {
            Log::warning('bling.invoice.fetch_failed', ['nfe_id' => $nfeId, 'error' => $exception->getMessage()]);

            return null;
        }

        $nota = $resposta['data'] ?? null;

        // Primeira nota real que passar por aqui vai ao log inteira de
        // propósito: os nomes de campo desta rota não estão na referência
        // pública acessível (o site do Bling só serve a casca da SPA fora
        // do navegador), então o mapeamento acima foi feito pelos nomes
        // documentados no artefato do projeto — vale conferir contra o
        // payload de verdade na primeira vez, em vez de assumir.
        Log::info('bling.invoice.fetched', ['nfe_id' => $nfeId, 'payload' => $nota]);

        return is_array($nota) ? $nota : null;
    }

    /**
     * XML e DANFE nos mesmos caminhos das notas emitidas por nós.
     *
     * Campos confirmados no payload REAL de GET /nfe/{id} (nota 26759176098,
     * 2026-09-02): a própria nota traz `xml`, `linkDanfe` e `linkPDF` —
     * não precisa da rota /nfe/documento/{chave}, que fica só de reserva
     * pro caso de `xml` vir vazio numa nota já autorizada.
     *
     * O PDF é SEMPRE o nosso DANFE (NFeDanfeService, layout e logo da
     * KazaKora), gerado do XML autorizado: pedido do Lira em 22/10/2026
     * para a série 3 (notas do Bling) sair igual à série 2. O `linkPDF` do
     * Bling não é baixado nem guardado; sem XML a nota fica sem PDF.
     * Notas antigas: `nfe:danfe-kazakora`.
     *
     * Best-effort: nota sem arquivo disponível continua registrada
     * (número, série, chave, situação), só sem XML/PDF.
     *
     * @param  array<string, mixed>  $nota
     */
    private function storeDocuments(Invoice $invoice, string $chave, array $nota): void
    {
        $nome = $chave !== '' ? $chave : ('bling-'.($nota['id'] ?? $invoice->id));

        $xml = $this->resolveConteudo($nota['xml'] ?? null) ?? ($chave !== '' ? $this->fetchXml($chave) : null);
        $atualizacao = [];

        if ($xml !== null) {
            $xmlPath = "invoices/{$invoice->order_id}/nfe-{$nome}.xml";
            Storage::disk('local')->put($xmlPath, $xml);
            $atualizacao['xml_path'] = $xmlPath;
        }

        $pdf = null;

        if ($xml !== null) {
            try {
                $pdf = $this->danfe->generate($xml);
            } catch (Throwable $exception) {
                Log::warning('bling.invoice.danfe_failed', ['chave' => $chave, 'error' => $exception->getMessage()]);
            }
        }

        if ($pdf !== null) {
            $danfePath = "invoices/{$invoice->order_id}/danfe-{$nome}.pdf";
            Storage::disk('local')->put($danfePath, $pdf);
            $atualizacao['danfe_path'] = $danfePath;
        }

        if ($atualizacao !== []) {
            $invoice->update($atualizacao);
        }
    }

    /**
     * O campo pode vir como o conteúdo em si, em base64, ou como link — o
     * Bling usa link em etiqueta e DANFE, então não dá pra assumir.
     */
    private function resolveConteudo(mixed $valor): ?string
    {
        if (! is_string($valor) || trim($valor) === '') {
            return null;
        }

        if (str_starts_with($valor, 'http')) {
            return $this->baixarLink($valor);
        }

        return $this->decodeIfBase64($valor);
    }

    private function baixarLink(mixed $link): ?string
    {
        if (! is_string($link) || ! str_starts_with($link, 'http')) {
            return null;
        }

        try {
            $resposta = Http::timeout(25)->get($link);
        } catch (Throwable $exception) {
            Log::warning('bling.invoice.download_failed', ['link' => $link, 'error' => $exception->getMessage()]);

            return null;
        }

        return $resposta->successful() ? $resposta->body() : null;
    }

    private function fetchXml(string $chave): ?string
    {
        try {
            $resposta = $this->client->get("nfe/documento/{$chave}");
        } catch (BlingException $exception) {
            Log::warning('bling.invoice.xml_failed', ['chave' => $chave, 'error' => $exception->getMessage()]);

            return null;
        }

        $dados = $resposta['data'] ?? $resposta;

        // A rota pode devolver o XML direto, em base64, ou um link pra
        // baixar (é o padrão do Bling pra etiqueta — ver
        // BlingOrderService::fetchLabel()). Cobre os três sem depender de
        // qual é, porque a referência não está acessível pra confirmar.
        if (is_string($dados)) {
            return $this->decodeIfBase64($dados);
        }

        if (is_array($dados)) {
            if (isset($dados['xml']) && is_string($dados['xml'])) {
                return $this->decodeIfBase64($dados['xml']);
            }

            $link = $dados['link'] ?? $dados['url'] ?? null;

            if (is_string($link) && $link !== '') {
                $arquivo = Http::timeout(20)->get($link);

                return $arquivo->successful() ? $arquivo->body() : null;
            }
        }

        Log::warning('bling.invoice.xml_shape_unknown', ['chave' => $chave, 'resposta' => $resposta]);

        return null;
    }

    private function decodeIfBase64(string $conteudo): string
    {
        if (str_contains($conteudo, '<')) {
            return $conteudo;
        }

        $decodificado = base64_decode($conteudo, true);

        return $decodificado !== false && str_contains($decodificado, '<') ? $decodificado : $conteudo;
    }
}
