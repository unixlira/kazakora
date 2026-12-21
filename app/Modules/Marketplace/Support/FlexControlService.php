<?php

namespace App\Modules\Marketplace\Support;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\FlexPickupReceipt;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\MarketplaceClaim;
use App\Modules\Marketplace\Models\PrintJob;
use App\Notifications\FlexShipmentAlertNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * O controle dos envios Flex depois que a caixa sai daqui — pedido do
 * usuário em 2026-09-11, depois de dois problemas com a transportadora:
 *
 * 1. uma bicicleta que saiu e nunca voltou (pedido #1384: etiqueta impressa
 *    11:51, separada 12:22, venda cancelada 19:32 — e o Mercado Livre nunca
 *    registrou a rota iniciada; o estoque voltou sozinho no sistema como se
 *    ela estivesse na prateleira);
 * 2. entregador que leva o pacote e não marca no app do ML que iniciou a
 *    rota.
 *
 * A regra de cada alerta mora em alertas(). Quem sabe o que o canal diz é o
 * espelho gravado por ShipmentService (channel_*); quem sabe o que
 * aconteceu AQUI é o KoraFlex (ready_for_pickup_at, collected_at e o
 * recibo). O alerta nasce do desencontro entre os dois.
 *
 * Nada aqui consulta o Mercado Livre sozinho, exceto sincronizar(): a tela
 * lê só o banco.
 */
class FlexControlService
{
    public const NIVEL_ERRO = 'erro';

    public const NIVEL_AVISO = 'aviso';

    /** Informativo: aparece no detalhe, não conta como pendência nem notifica. */
    public const NIVEL_INFO = 'info';

    /** Prefixo da chave do contador do menu; a chave leva o dia (ver chaveContagem()). */
    public const CACHE_CONTAGEM = 'flex.controle.atrasados_hoje';

    /**
     * O único alerta que vai pro sino e pro contador do menu (pedido do Lira
     * em 21/12: "quero que fique só os que estão atrasados do dia aparecendo
     * como notificação"). Regra em atrasoDeHoje().
     */
    public const ALERTA_ATRASADO_HOJE = 'atrasado_hoje';

    /** Liga na carga inicial (flex:acompanhar-envios --sem-notificar): registra sem avisar. */
    public static bool $silenciar = false;

    public const RESOLUCOES = [
        ChannelShipment::RETURN_BACK_IN_STORE => 'Produto está na loja',
        ChannelShipment::RETURN_CLOSED_WITHOUT_ITEM => 'Encerrado sem o produto voltar',
        ChannelShipment::RETURN_CHECKED => 'Conferido, sem problema',
    ];

    /**
     * Por que um envio que o Mercado Livre deu como entregue nunca foi
     * bipado no KoraFlex (pedido explícito 2026-10-13). "outro" exige
     * a explicação escrita.
     */
    public const JUSTIFICATIVAS = [
        'esqueceu' => 'Esquecemos de bipar',
        'app_fora' => 'KoraFlex fora do ar ou sem internet',
        'entregador_levou' => 'Entregador levou sem passar pelo KoraFlex',
        'outro_caminho' => 'Saiu por outro caminho (troca, reenvio, retirada)',
        'outro' => 'Outro motivo',
    ];

    private const TIPOS_RECLAMACAO = [
        'mediations' => 'Mediação',
        'returns' => 'Devolução',
        'cancellations' => 'Cancelamento',
    ];

    public function __construct(private readonly FlexPickupService $pickup) {}

    /** Todo envio Flex do Mercado Livre, com o que a tela e os alertas precisam. */
    public function query(): Builder
    {
        return ChannelShipment::query()
            ->where('channel', MarketplaceAccount::CHANNEL_MERCADO_LIVRE)
            ->where('shipping_method', ChannelShipment::METHOD_FLEX)
            ->whereHas('order')
            ->with([
                'order.items:id,order_id,product_id,product_name,quantity',
                'order.items.product:id,sku',
                'order.pickupReceipt',
                'order.marketplaceClaims',
            ]);
    }

    /**
     * Hora da impressão (bem-sucedida) da etiqueta de cada pedido, numa
     * query só — a lista do mês tem dezenas de linhas.
     *
     * @param  iterable<int>  $pedidos
     * @return array<int, string>
     */
    public function etiquetasImpressas(iterable $pedidos): array
    {
        $ids = collect($pedidos)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return PrintJob::query()
            ->whereIn('order_id', $ids)
            ->where('is_thank_you', false)
            ->where('status', PrintJob::STATUS_PRINTED)
            ->orderBy('printed_at')
            ->get(['order_id', 'printed_at', 'updated_at'])
            ->groupBy('order_id')
            ->map(fn (Collection $jobs) => (string) ($jobs->first()->printed_at ?? $jobs->first()->updated_at))
            ->all();
    }

    /**
     * Os alertas de um envio. Cada um diz O QUE fazer, não só o que houve:
     * quem abre a tela é quem vai atrás do produto.
     *
     * @return list<array{codigo: string, nivel: string, titulo: string, detalhe: string, resolvido: bool}>
     */
    public function alertas(ChannelShipment $envio, ?string $etiquetaImpressaEm = null): array
    {
        $pedido = $envio->order;

        if (! $pedido) {
            return [];
        }

        $alertas = [];
        $resolvidos = $envio->flex_alerts_resolved ?? [];

        // App KoraFlex desligado (21/12): collected_at, ready_for_pickup_at e
        // o recibo só existem quando alguém bipa no app. Com ele fora, a
        // falta deles não quer dizer nada — nenhum alerta nasce disso.
        $app = $this->appAtivo();
        $coletadoEm = $app ? $pedido->collected_at : null;

        $add = function (string $codigo, string $nivel, string $titulo, string $detalhe) use (&$alertas, $resolvidos) {
            $alertas[] = [
                'codigo' => $codigo,
                'nivel' => $nivel,
                'titulo' => $titulo,
                'detalhe' => $detalhe,
                'resolvido' => $nivel !== self::NIVEL_INFO && in_array($codigo, $resolvidos, true),
            ];
        };

        $cancelada = $pedido->status === Order::STATUS_CANCELLED;
        $estoqueDevolvido = $pedido->stock_restored_at
            ? ' O estoque foi devolvido no sistema em '.$this->hora($pedido->stock_restored_at).', como se o produto estivesse aqui.'
            : '';

        // --- Atrasado hoje, segundo o Mercado Livre ----------------------
        if ($atraso = $this->atrasoDeHoje($envio)) {
            $add(self::ALERTA_ATRASADO_HOJE, self::NIVEL_ERRO, 'Atrasado hoje', $atraso);
        }

        // --- Venda cancelada com o produto fora da prateleira -------------
        if ($cancelada && $envio->channel_delivered_at) {
            $add(
                'cancelada_apos_entrega',
                self::NIVEL_ERRO,
                'Entregue e depois cancelada — o produto precisa voltar',
                'O Mercado Livre entregou ao comprador em '.$this->hora($envio->channel_delivered_at)
                .' e a venda foi cancelada depois. Confirme aqui quando o produto voltar.'.$estoqueDevolvido,
            );
        } elseif ($cancelada && ($envio->channel_shipped_at || $coletadoEm)) {
            $saiu = $coletadoEm ?? $envio->channel_shipped_at;

            $add(
                'cancelada_em_rota',
                self::NIVEL_ERRO,
                'Cancelada depois de sair com o entregador',
                'O pacote saiu daqui em '.$this->hora($saiu).' e a venda foi cancelada'
                .($envio->channel_cancelled_at ? ' em '.$this->hora($envio->channel_cancelled_at) : '')
                .'. O produto precisa voltar pra loja.'.$estoqueDevolvido,
            );
        } elseif ($cancelada && ($pedido->packed_at || ($app && $pedido->ready_for_pickup_at) || $etiquetaImpressaEm)) {
            // O caso da bicicleta: separada, etiquetada, cancelada, e o ML
            // sem nenhum registro de saída. Ou ela está na prateleira, ou
            // saiu com um entregador que não iniciou a rota — só quem olha
            // a prateleira sabe.
            $separada = ($app ? $pedido->ready_for_pickup_at : null) ?? $pedido->packed_at;

            $add(
                'cancelada_apos_separar',
                self::NIVEL_ERRO,
                'Cancelada depois de separada — confira se o produto está aqui',
                ($etiquetaImpressaEm ? 'Etiqueta impressa em '.$this->hora($etiquetaImpressaEm).'; ' : '')
                .($separada ? 'caixa separada em '.$this->hora($separada).'; ' : '')
                .'venda cancelada'.($envio->channel_cancelled_at ? ' em '.$this->hora($envio->channel_cancelled_at) : '')
                .'. O Mercado Livre nunca registrou a saída em rota: se o entregador levou a caixa, ele não iniciou a rota e o produto precisa voltar.'
                .$estoqueDevolvido,
            );
        }

        // --- Não entregue / devolvido pelo canal --------------------------
        if (! $cancelada && ($envio->channel_not_delivered_at || $envio->channel_returned_at || $envio->channel_status === 'not_delivered')) {
            $add(
                'nao_entregue',
                self::NIVEL_ERRO,
                $envio->channel_returned_at ? 'Devolvido pelo Mercado Livre — confirme que chegou' : 'Não entregue ao comprador — o produto deve voltar',
                $envio->channel_returned_at
                    ? 'O Mercado Livre diz que devolveu em '.$this->hora($envio->channel_returned_at).'. Confira se o produto está mesmo aqui.'
                    : 'Tentativa de entrega sem sucesso'.($envio->channel_not_delivered_at ? ' em '.$this->hora($envio->channel_not_delivered_at) : '')
                    .($envio->channel_substatus ? " ({$envio->channel_substatus})" : '').'. Acompanhe até o produto voltar.',
            );
        }

        // --- Reclamação / devolução aberta no canal -----------------------
        foreach ($pedido->marketplaceClaims ?? [] as $reclamacao) {
            /** @var MarketplaceClaim $reclamacao */
            if ($reclamacao->status !== 'opened') {
                continue;
            }

            $tipo = self::TIPOS_RECLAMACAO[$reclamacao->type] ?? 'Reclamação';

            $add(
                'reclamacao_'.$reclamacao->external_claim_id,
                $reclamacao->type === 'returns' ? self::NIVEL_ERRO : self::NIVEL_AVISO,
                "{$tipo} aberta no Mercado Livre",
                "{$tipo} #{$reclamacao->external_claim_id} aberta em ".$this->hora($reclamacao->claim_created_at)
                .($reclamacao->type === 'returns' ? '. O produto vai voltar: confirme aqui quando chegar.' : '.'),
            );
        }

        // --- Entregador que não iniciou a rota ----------------------------
        $horasRota = max(1, (int) config('services.koraflex.route_alert_hours', 2));

        if ($app && ! $cancelada && $pedido->collected_at && ! $envio->channel_shipped_at && ! $envio->channel_delivered_at
            && $pedido->collected_at->lte(now()->subHours($horasRota))) {
            $add(
                'rota_nao_iniciada',
                self::NIVEL_ERRO,
                'O entregador não iniciou a rota',
                'Entregue ao entregador em '.$this->hora($pedido->collected_at)
                .' (há '.$this->duracao($pedido->collected_at, now()).') e o Mercado Livre ainda não mostra o pacote em rota.'
                .($pedido->pickupReceipt?->photo_path ? ' A retirada tem foto e assinatura.' : ''),
            );
        }

        if ($app && ! $cancelada && $pedido->collected_at && $envio->channel_shipped_at
            && $envio->channel_shipped_at->gt($pedido->collected_at->copy()->addHours($horasRota))) {
            $add(
                'rota_tardia',
                self::NIVEL_INFO,
                'Rota iniciada com atraso',
                'Retirado aqui em '.$this->hora($pedido->collected_at).', rota iniciada no Mercado Livre só em '
                .$this->hora($envio->channel_shipped_at).' ('.$this->duracao($pedido->collected_at, $envio->channel_shipped_at).' depois).',
            );
        }

        // --- Caixa que devia ter saído e está aqui ------------------------
        // Só com o app: "sem entrega ao entregador registrada" é o KoraFlex
        // que registra. Sem ele, quem cobre isso é o "Atrasado hoje".
        if ($app && ! $cancelada && $pedido->status === Order::STATUS_PAID && ! $pedido->collected_at
            && ! $envio->channel_shipped_at && ! $envio->channel_delivered_at
            && $pedido->created_at && $pedido->created_at->lt($this->pickup->janela()['de'])) {
            $add(
                'nao_saiu',
                self::NIVEL_AVISO,
                'Deveria ter saído e ainda não saiu',
                'Venda de '.$this->hora($pedido->created_at).' sem entrega ao entregador registrada'
                .($pedido->ready_for_pickup_at ? ' (bipada como pronta em '.$this->hora($pedido->ready_for_pickup_at).')' : '').'.',
            );
        }

        // --- Entregue no ML sem passar pelo KoraFlex ----------------------
        if ($this->precisaJustificar($envio)) {
            $add(
                'entregue_sem_bipar',
                self::NIVEL_AVISO,
                'Entregue no Mercado Livre sem bipar no KoraFlex',
                'O Mercado Livre registrou a entrega ao comprador em '.$this->hora($envio->channel_delivered_at)
                .($envio->channel_shipped_at ? ' (rota iniciada em '.$this->hora($envio->channel_shipped_at).')' : '')
                .', mas a caixa nunca foi bipada no KoraFlex. Registre o motivo.',
            );
        }

        // --- Retirada sem prova -------------------------------------------
        if ($app && $pedido->collected_at && ! $pedido->pickupReceipt?->photo_path) {
            $add(
                'sem_comprovante',
                self::NIVEL_INFO,
                $pedido->pickupReceipt?->signature_path ? 'Retirada sem foto' : 'Retirada sem assinatura e sem foto',
                'A entrega ao entregador foi registrada sem '.($pedido->pickupReceipt?->signature_path ? 'a foto' : 'comprovante').'.',
            );
        }

        return $alertas;
    }

    /**
     * Só o que ainda pede ação de alguém: nem informativo, nem resolvido.
     *
     * @return list<array<string, mixed>>
     */
    public function alertasAbertos(ChannelShipment $envio, ?string $etiquetaImpressaEm = null): array
    {
        return array_values(array_filter(
            $this->alertas($envio, $etiquetaImpressaEm),
            fn (array $alerta) => $alerta['nivel'] !== self::NIVEL_INFO && ! $alerta['resolvido'],
        ));
    }

    /**
     * Recalcula e grava os alertas de um envio, e avisa na sineta os que
     * são novos. Chamado depois de cada sincronização com o ML, de cada
     * ação na tela e pela rotina de acompanhamento (o alerta de rota
     * depende do relógio, não de evento nenhum).
     */
    public function reavaliar(ChannelShipment $envio, bool $notificar = true): void
    {
        try {
            $envio->loadMissing(['order.pickupReceipt', 'order.marketplaceClaims']);

            $impressa = $envio->order ? ($this->etiquetasImpressas([$envio->order_id])[$envio->order_id] ?? null) : null;
            $abertos = $this->alertasAbertos($envio, $impressa);
            $codigos = array_column($abertos, 'codigo');
            $jaAvisados = $envio->flex_alerts_notified ?? [];
            $novos = array_values(array_filter($abertos, fn (array $a) => ! in_array($a['codigo'], $jaAvisados, true)));

            $envio->forceFill([
                'flex_alerts' => $codigos ?: null,
                'flex_alerts_notified' => $novos
                    ? array_values(array_unique([...$jaAvisados, ...array_column($novos, 'codigo')]))
                    : ($envio->flex_alerts_notified ?: null),
            ]);

            if ($envio->isDirty()) {
                $envio->save();
                Cache::forget($this->chaveContagem());
            }

            // Sino só pro atrasado do dia (21/12). Os outros alertas seguem
            // marcados como avisados e visíveis nas abas, mas não tocam o sino.
            $paraOSino = array_values(array_filter($novos, fn (array $a) => $a['codigo'] === self::ALERTA_ATRASADO_HOJE));

            if ($notificar && ! self::$silenciar && $paraOSino && $envio->order) {
                $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

                foreach ($paraOSino as $alerta) {
                    if ($admins->isNotEmpty()) {
                        Notification::send($admins, new FlexShipmentAlertNotification($envio->order, $alerta['titulo'], $alerta['detalhe'], $alerta['codigo']));
                    }

                    Log::warning('flex.controle.alerta', [
                        'pedido' => $envio->order_id,
                        'envio' => $envio->external_shipment_id,
                        'codigo' => $alerta['codigo'],
                    ]);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('flex.controle.reavaliar_falhou', ['envio' => $envio->id, 'message' => $exception->getMessage()]);
        }
    }

    /**
     * Contador do menu lateral: só os atrasados de HOJE (21/12). Calculado
     * na hora em vez de ler flex_alerts: ao virar o dia o atrasado de ontem
     * sai do número sem esperar a rotina rodar. A chave do cache leva o dia
     * pelo mesmo motivo.
     */
    public function contagemDeAlertas(): int
    {
        return (int) Cache::remember($this->chaveContagem(), 300, fn () => $this->atrasadosHoje()->count());
    }

    /**
     * Os envios atrasados hoje que ninguém deu como conferidos.
     *
     * @param  Collection<int, ChannelShipment>|null  $envios  já carregados (a tela); null = busca os candidatos
     * @return Collection<int, ChannelShipment>
     */
    public function atrasadosHoje(?Collection $envios = null): Collection
    {
        $envios ??= $this->query()
            ->where(function (Builder $q) {
                $q->whereDate('promised_delivery_on', today())
                    ->orWhere(fn (Builder $semPromessa) => $semPromessa->whereNull('promised_delivery_on')
                        ->where('channel_shipments.created_at', '>=', now()->subDays(7)));
            })
            ->get();

        return $envios
            ->filter(fn (ChannelShipment $envio) => $this->atrasoDeHoje($envio) !== null
                && ! in_array(self::ALERTA_ATRASADO_HOJE, $envio->flex_alerts_resolved ?? [], true))
            ->values();
    }

    private function chaveContagem(): string
    {
        return self::CACHE_CONTAGEM.'.'.today()->toDateString();
    }

    /** App KoraFlex (celular do galpão) em uso? Desligado desde 21/12 — ver config services.koraflex.app_ativo. */
    public function appAtivo(): bool
    {
        return (bool) config('services.koraflex.app_ativo', false);
    }

    /**
     * Dia em que o envio tem que chegar ao comprador: o que o Mercado Livre
     * prometeu (promised_delivery_on = shipping_option.estimated_delivery_limit,
     * ver ShipmentService::dataPrometida()). Envio sem promessa gravada (os
     * antigos, de antes de out/2026) usa o dia de despacho da venda pela
     * janela do corte (FlexPickupService::janela()): venda até o corte sai
     * no mesmo dia, depois do corte no dia seguinte.
     */
    public function diaDaEntrega(ChannelShipment $envio): ?CarbonImmutable
    {
        if ($envio->promised_delivery_on) {
            return CarbonImmutable::parse($envio->promised_delivery_on->toDateString(), config('app.timezone'))->startOfDay();
        }

        $vendida = $envio->order?->created_at;

        if (! $vendida) {
            return null;
        }

        $vendida = CarbonImmutable::parse($vendida);
        $corteDoDia = $this->pickup->janela($vendida)['ate'];

        return ($vendida->lte($corteDoDia) ? $vendida : $vendida->addDay())->startOfDay();
    }

    /**
     * ATRASADO DO DIA (pedido do Lira em 21/12). Devolve o motivo, ou null.
     *
     * Só conta envio Flex do ML que tinha que chegar ao comprador HOJE
     * (diaDaEntrega()), com a venda de pé, ainda não entregue nem devolvido,
     * e que o próprio Mercado Livre mostra atrasado:
     *
     * 1. o ML registrou tentativa sem sucesso (channel_not_delivered_at /
     *    channel_status = not_delivered);
     * 2. o ML marcou o envio como atrasado (channel_substatus com "delayed");
     * 3. não saiu em rota no ML (channel_shipped_at vazio) até a hora limite
     *    da rota — config services.koraflex.rota_ate, 17:00. Em produção
     *    (21/12, 178 envios) a rota começa entre 15h e 16h no dia da
     *    entrega; depois das 17h só houve 3 casos (17h e 18h);
     * 4. saiu em rota e não foi entregue até a hora limite da entrega —
     *    services.koraflex.entrega_ate, 21:00 (as entregas vão até 21h; uma
     *    só às 23h em 178).
     *
     * Ontem não conta: passou da meia-noite, o dia da entrega deixa de ser
     * hoje e o envio sai da lista, do menu e do sino. Nada aqui usa bipagem
     * do KoraFlex: vale com o app ligado ou desligado.
     */
    public function atrasoDeHoje(ChannelShipment $envio, ?CarbonInterface $agora = null): ?string
    {
        $pedido = $envio->order;
        $agora = CarbonImmutable::parse($agora ?? now());

        if (! $pedido || $pedido->status === Order::STATUS_CANCELLED || $envio->channel_status === 'cancelled'
            || $envio->channel_cancelled_at || $envio->channel_delivered_at || $envio->channel_returned_at) {
            return null;
        }

        $dia = $this->diaDaEntrega($envio);

        if (! $dia || ! $dia->isSameDay($agora)) {
            return null;
        }

        if ($envio->channel_not_delivered_at || $envio->channel_status === 'not_delivered') {
            return 'O Mercado Livre registrou tentativa de entrega sem sucesso'
                .($envio->channel_not_delivered_at ? ' em '.$this->hora($envio->channel_not_delivered_at) : '')
                .($envio->channel_substatus ? " ({$envio->channel_substatus})" : '').'. A entrega era pra hoje.';
        }

        if (str_contains((string) $envio->channel_substatus, 'delayed')) {
            return 'O Mercado Livre marcou o envio como atrasado ('.$envio->channel_substatus.'). A entrega era pra hoje.';
        }

        $rotaAte = $this->horaDoDia($agora, (string) config('services.koraflex.rota_ate', '17:00'));
        $entregaAte = $this->horaDoDia($agora, (string) config('services.koraflex.entrega_ate', '21:00'));

        if (! $envio->channel_shipped_at && $agora->gte($rotaAte)) {
            return 'A entrega era pra hoje e o Mercado Livre não mostra o pacote em rota até '.$rotaAte->format('H:i').'.';
        }

        if ($envio->channel_shipped_at && $agora->gte($entregaAte)) {
            return 'Em rota desde '.$this->hora($envio->channel_shipped_at).' e ainda não entregue às '.$entregaAte->format('H:i').'. A entrega era pra hoje.';
        }

        return null;
    }

    private function horaDoDia(CarbonImmutable $dia, string $hhmm): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm.':0'));

        return $dia->setTime($h, $m);
    }

    /**
     * Uma pessoa encerra os alertas abertos do envio — o produto voltou,
     * não vai voltar, ou foi conferido e não há problema. Grava quem, quando
     * e o porquê: é essa anotação que vale numa discussão futura.
     */
    public function resolver(ChannelShipment $envio, string $tipo, ?string $nota, User $usuario): void
    {
        $envio->loadMissing(['order.pickupReceipt', 'order.marketplaceClaims']);
        $impressa = $this->etiquetasImpressas([$envio->order_id])[$envio->order_id] ?? null;

        // Resolve só o que estava aberto AGORA, e antes de gravar a
        // resolução — por isso limpa as resolvidas pra recalcular do zero.
        $envio->flex_alerts_resolved = null;
        $codigos = array_column($this->alertasAbertos($envio, $impressa), 'codigo');

        $envio->forceFill([
            'return_resolution' => $tipo,
            'return_resolved_at' => now(),
            'return_resolved_by' => $usuario->id,
            'return_note' => $nota ? trim($nota) : null,
            'flex_alerts_resolved' => $codigos ?: null,
        ])->save();

        $this->reavaliar($envio, notificar: false);
    }

    /** A caixa passou pelo KoraFlex: bipada como pronta ou entregue ao entregador por ele. */
    public function bipada(?Order $pedido): bool
    {
        if (! $this->appAtivo()) {
            return false;
        }

        return $pedido?->ready_for_pickup_at !== null || $pedido?->collected_at !== null;
    }

    /**
     * Entregue ao comprador segundo o ML, saiu depois que o KoraFlex passou
     * a valer, nunca foi bipada e ninguém justificou ainda.
     */
    public function precisaJustificar(ChannelShipment $envio): bool
    {
        // App desligado (21/12): não bipado fica quieto, ninguém justifica.
        if (! $this->appAtivo() || ! $envio->channel_delivered_at || $envio->koraflex_justification || $this->bipada($envio->order)) {
            return false;
        }

        $saiu = $envio->channel_shipped_at ?? $envio->channel_delivered_at;

        return $saiu->gte(\Illuminate\Support\Carbon::parse((string) config('services.koraflex.inicio', '2026-09-11'))->startOfDay());
    }

    /** Saiu daqui (KoraFlex ou rota no ML) e ainda não chegou ao comprador nem voltou. */
    public function naFila(ChannelShipment $envio): bool
    {
        return $envio->order?->status !== Order::STATUS_CANCELLED
            && (($this->appAtivo() && $envio->order?->collected_at) || $envio->channel_shipped_at)
            && ! $envio->channel_delivered_at
            && ! $envio->channel_returned_at;
    }

    /** Entregue ao comprador e a venda continua de pé. */
    public function entregue(ChannelShipment $envio): bool
    {
        return $envio->channel_delivered_at !== null
            && ! $envio->channel_returned_at
            && $envio->order?->status !== Order::STATUS_CANCELLED;
    }

    /** Registra o motivo de um envio entregue sem bipar. Grava quem e quando. */
    public function justificar(ChannelShipment $envio, string $motivo, ?string $nota, User $usuario): void
    {
        $envio->forceFill([
            'koraflex_justification' => $motivo,
            'koraflex_justification_note' => $nota ? trim($nota) : null,
            'koraflex_justified_at' => now(),
            'koraflex_justified_by' => $usuario->id,
        ])->save();

        $this->reavaliar($envio, notificar: false);
    }

    public function desfazerJustificativa(ChannelShipment $envio): void
    {
        $envio->forceFill([
            'koraflex_justification' => null,
            'koraflex_justification_note' => null,
            'koraflex_justified_at' => null,
            'koraflex_justified_by' => null,
        ])->save();

        // Sem notificar: o alerta que volta já tinha sido avisado.
        $this->reavaliar($envio, notificar: false);
    }

    public function desfazerResolucao(ChannelShipment $envio): void
    {
        $envio->forceFill([
            'return_resolution' => null,
            'return_resolved_at' => null,
            'return_resolved_by' => null,
            'return_note' => null,
            'flex_alerts_resolved' => null,
        ])->save();

        // Sem notificar: os alertas que voltam já tinham sido avisados.
        $this->reavaliar($envio, notificar: false);
    }

    /**
     * Onde o pacote está, numa palavra — a coluna "Situação" da tela.
     *
     * @return array{codigo: string, rotulo: string}
     */
    public function situacao(ChannelShipment $envio): array
    {
        $pedido = $envio->order;

        return match (true) {
            $pedido?->status === Order::STATUS_CANCELLED => ['codigo' => 'cancelada', 'rotulo' => 'Cancelada'],
            $envio->channel_returned_at !== null => ['codigo' => 'devolvida', 'rotulo' => 'Devolvida pelo ML'],
            $envio->channel_delivered_at !== null => ['codigo' => 'entregue', 'rotulo' => 'Entregue ao comprador'],
            $envio->channel_not_delivered_at !== null || $envio->channel_status === 'not_delivered' => ['codigo' => 'nao_entregue', 'rotulo' => 'Não entregue'],
            $envio->channel_shipped_at !== null => ['codigo' => 'em_rota', 'rotulo' => 'Em rota'],
            $this->appAtivo() && $pedido?->collected_at !== null => ['codigo' => 'com_entregador', 'rotulo' => 'Com o entregador, sem rota'],
            $this->appAtivo() && $pedido?->ready_for_pickup_at !== null => ['codigo' => 'pronta', 'rotulo' => 'Pronta, esperando coleta'],
            default => ['codigo' => 'na_loja', 'rotulo' => 'Na loja'],
        };
    }

    /**
     * Uma linha da tela, já com tudo do detalhe — abrir o detalhe não faz
     * requisição nova.
     *
     * @param  array<int, string>  $impressas
     * @param  array<int, string>  $usuarios
     * @return array<string, mixed>
     */
    public function linha(ChannelShipment $envio, array $impressas = [], array $usuarios = []): array
    {
        $pedido = $envio->order;
        $recibo = $pedido?->pickupReceipt;
        $impressa = $impressas[$envio->order_id] ?? null;
        $alertas = $this->alertas($envio, $impressa);

        return [
            'id' => $envio->id,
            'pedido' => $pedido?->id,
            'venda' => $pedido?->external_order_id,
            'envio' => $envio->external_shipment_id,
            'cliente' => trim((string) ($pedido?->shipping_recipient_name ?: $pedido?->shipping_name)) ?: null,
            'cidade' => $pedido ? trim(($pedido->shipping_city ?: '').($pedido->shipping_state ? '/'.$pedido->shipping_state : '')) : null,
            'endereco' => $pedido ? implode(' — ', array_filter([
                trim(($pedido->shipping_street ?? '').' '.($pedido->shipping_number ?? '')),
                $pedido->shipping_neighborhood,
                $pedido->shipping_zip,
            ])) : null,
            'itens' => $pedido?->items->map(fn ($item) => [
                'nome' => $item->product_name,
                'sku' => $item->product?->sku,
                'qtd' => (int) $item->quantity,
            ])->values()->all() ?? [],
            'total' => $pedido ? (float) $pedido->total : null,
            'statusPedido' => $pedido?->status,
            'situacao' => $this->situacao($envio),
            'linhaDoTempo' => [
                'vendidaEm' => $pedido?->created_at?->toIso8601String(),
                'etiquetaImpressaEm' => $impressa ? \Illuminate\Support\Carbon::parse($impressa)->toIso8601String() : null,
                'separadaEm' => $pedido?->packed_at?->toIso8601String(),
                'bipadaEm' => $pedido?->ready_for_pickup_at?->toIso8601String(),
                'entregueAoEntregadorEm' => $pedido?->collected_at?->toIso8601String(),
                'rotaIniciadaEm' => $envio->channel_shipped_at?->toIso8601String(),
                'primeiraVisitaEm' => $envio->channel_first_visit_at?->toIso8601String(),
                'entregueEm' => $envio->channel_delivered_at?->toIso8601String(),
                'naoEntregueEm' => $envio->channel_not_delivered_at?->toIso8601String(),
                'devolvidoEm' => $envio->channel_returned_at?->toIso8601String(),
                'canceladoEm' => $envio->channel_cancelled_at?->toIso8601String(),
                'estoqueDevolvidoEm' => $pedido?->stock_restored_at?->toIso8601String(),
            ],
            'canal' => [
                'status' => $envio->channel_status,
                'substatus' => $envio->channel_substatus,
                'conferidoEm' => $envio->channel_status_checked_at?->toIso8601String(),
            ],
            'recibo' => $recibo ? $this->recibo($recibo) : null,
            'alertas' => $alertas,
            'atrasadoHoje' => in_array(self::ALERTA_ATRASADO_HOJE, array_column(array_filter($alertas, fn ($a) => ! $a['resolvido']), 'codigo'), true),
            'alertasAbertos' => count(array_filter($alertas, fn ($a) => $a['nivel'] !== self::NIVEL_INFO && ! $a['resolvido'])),
            'resolucao' => $envio->return_resolution ? [
                'tipo' => $envio->return_resolution,
                'rotulo' => self::RESOLUCOES[$envio->return_resolution] ?? $envio->return_resolution,
                'em' => $envio->return_resolved_at?->toIso8601String(),
                'por' => $usuarios[$envio->return_resolved_by] ?? null,
                'nota' => $envio->return_note,
            ] : null,
            'koraflex' => [
                'bipada' => $this->bipada($pedido),
                'precisaJustificar' => $this->precisaJustificar($envio),
                'justificativa' => $envio->koraflex_justification ? [
                    'motivo' => $envio->koraflex_justification,
                    'rotulo' => self::JUSTIFICATIVAS[$envio->koraflex_justification] ?? $envio->koraflex_justification,
                    'nota' => $envio->koraflex_justification_note,
                    'em' => $envio->koraflex_justified_at?->toIso8601String(),
                    'por' => $usuarios[$envio->koraflex_justified_by] ?? null,
                ] : null,
            ],
            'reclamacoes' => $pedido?->marketplaceClaims->map(fn (MarketplaceClaim $r) => [
                'id' => $r->external_claim_id,
                'tipo' => self::TIPOS_RECLAMACAO[$r->type] ?? ($r->type ?? 'Reclamação'),
                'status' => $r->status === 'opened' ? 'Aberta' : ($r->status === 'closed' ? 'Fechada' : $r->status),
                'abertaEm' => $r->claim_created_at?->toIso8601String(),
            ])->values()->all() ?? [],
        ];
    }

    /** @return array<string, mixed> */
    public function recibo(FlexPickupReceipt $recibo): array
    {
        return [
            'id' => $recibo->id,
            'entregador' => $recibo->carrier_name,
            'retiradoEm' => $recibo->collected_at?->toIso8601String(),
            'caixas' => $recibo->orders_count,
            'assinatura' => $recibo->signature_path !== null,
            'foto' => $recibo->photo_path !== null,
            'consentidoEm' => $recibo->consented_at?->toIso8601String(),
            'retido' => $recibo->retido(),
            'retidoEm' => $recibo->legal_hold_at?->toIso8601String(),
            'motivoRetencao' => $recibo->legal_hold_reason,
        ];
    }

    /**
     * Pendência aberta em algum pedido do recibo — o que impede a rotina de
     * retenção de apagar a foto: imagem de entrega em disputa é prova.
     */
    public function reciboEmDisputa(FlexPickupReceipt $recibo): bool
    {
        $pedidos = collect($recibo->order_ids ?? [])->filter()->all();

        if (! $pedidos) {
            return false;
        }

        $envios = $this->query()->whereIn('order_id', $pedidos)->get();
        $impressas = $this->etiquetasImpressas($pedidos);

        return $envios->contains(fn (ChannelShipment $envio) => $this->alertasAbertos($envio, $impressas[$envio->order_id] ?? null) !== []
            || $envio->return_resolution === ChannelShipment::RETURN_CLOSED_WITHOUT_ITEM);
    }

    private function hora(CarbonInterface|string|null $valor): string
    {
        if (! $valor) {
            return '—';
        }

        $data = $valor instanceof CarbonInterface ? $valor : \Illuminate\Support\Carbon::parse($valor);

        return $data->format('d/m H:i');
    }

    private function duracao(CarbonInterface $de, CarbonInterface $ate): string
    {
        $minutos = (int) abs($de->diffInMinutes($ate));

        if ($minutos < 60) {
            return "{$minutos} min";
        }

        $horas = intdiv($minutos, 60);

        return $horas < 48 ? "{$horas}h" : intdiv($horas, 24).' dias';
    }
}
