<?php

namespace App\Modules\Checkout\Rastreio;

use App\Modules\Checkout\Jobs\RegistrarRastreioInternacionalJob;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\RastreioInternacional;
use App\Modules\Marketplace\Models\ChannelShipment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rastreio internacional dos pedidos de dropshipping (28/11/2026).
 *
 * Fluxo: o código entra no pedido (colado no admin ou gravado no envio) →
 * job registra no provedor (uma vez, gasta cota) → eventos chegam pelo
 * webhook e, de reserva, pelo comando rastreio:internacional 2x/dia. A tela
 * do cliente só lê o cache (rastreios_internacionais).
 *
 * Cota (17TRACK grátis ≈ 100/mês): só registra código de pedido do site que
 * tem produto de fornecedor estrangeiro, ou código que o rastreio de hoje
 * (Correios, Melhor Envio) não cobre; o colado no admin sempre registra. E
 * para de registrar ao chegar em services.seventeen_track.cota_mes no mês.
 */
class RastreiosInternacionais
{
    /** Fornecedor estrangeiro / marketplace de dropshipping no cadastro do produto. */
    private const FORNECEDOR_ESTRANGEIRO = '/ali\s*express|aliexpress|alibaba|cainiao|temu|shein|dhgate|banggood|1688\.com|taobao|cjdropshipping|\bcj\b/i';

    /** Código nacional dos Correios (o rastreio de hoje já cobre). */
    private const CORREIOS_NACIONAL = '/^[A-Z]{2}\d{9}BR$/';

    public function __construct(private readonly ProvedorDeRastreio $provedor) {}

    public function ligado(): bool
    {
        return $this->provedor->ligado();
    }

    public static function normalizar(?string $codigo): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $codigo));
    }

    public static function temFornecedorEstrangeiro(Order $order): bool
    {
        $order->loadMissing('items.product');

        return $order->items->contains(function ($item) {
            $produto = $item->product;

            return $produto && preg_match(self::FORNECEDOR_ESTRANGEIRO, ($produto->fornecedor ?? '').' '.($produto->fornecedor_link ?? ''));
        });
    }

    /** Vale gastar cota com este código neste pedido. */
    public function deveAcompanhar(Order $order, string $codigo): bool
    {
        $codigo = self::normalizar($codigo);
        if ($codigo === '' || $order->origin !== Order::ORIGIN_STORE) {
            return false;
        }
        if (self::temFornecedorEstrangeiro($order)) {
            return true;
        }

        return ! preg_match(self::CORREIOS_NACIONAL, $codigo) && ! $order->melhorEnvioEnvio()->exists();
    }

    /**
     * Grava o código no pedido e manda registrar (fila). Manual = colado no admin.
     */
    public function salvarCodigo(Order $order, string $codigo, bool $manual = false): ?RastreioInternacional
    {
        $codigo = self::normalizar($codigo);
        if ($codigo === '' || (! $manual && ! $this->deveAcompanhar($order, $codigo))) {
            return null;
        }

        $rastreio = RastreioInternacional::query()->firstOrCreate(
            ['order_id' => $order->id, 'codigo' => $codigo],
            ['provedor' => $this->provedor->nome()],
        );

        if ($this->ligado() && ! $rastreio->registrado_em) {
            try {
                RegistrarRastreioInternacionalJob::dispatch($rastreio->id)->afterCommit();
            } catch (Throwable $e) {
                // Fila síncrona com a API fora: o erro fica no registro e o comando tenta de novo.
                report($e);
            }
        }

        return $rastreio;
    }

    /** Código gravado no envio (Melhor Envio/canal): registra se for de dropshipping. */
    public function aoSalvarEnvio(ChannelShipment $envio): void
    {
        if (! $this->ligado() || blank($envio->tracking_code) || ! ($envio->wasRecentlyCreated || $envio->wasChanged('tracking_code'))) {
            return;
        }
        $order = $envio->order;
        if ($order) {
            $this->salvarCodigo($order, (string) $envio->tracking_code);
        }
    }

    public function cotaEsgotada(): bool
    {
        $cota = (int) config('services.seventeen_track.cota_mes', 100);

        return $cota > 0 && RastreioInternacional::query()
            ->where('registrado_em', '>=', now()->startOfMonth())
            ->count() >= $cota;
    }

    /**
     * Registra no provedor e já busca os eventos. Exceção = o job tenta de novo.
     */
    public function registrar(RastreioInternacional $rastreio): void
    {
        if (! $this->ligado() || $rastreio->registrado_em) {
            return;
        }
        if ($this->cotaEsgotada()) {
            $rastreio->update(['erro' => 'Cota do mês do provedor de rastreio esgotada; registra no próximo mês.']);

            return;
        }

        $rastreio->increment('tentativas');

        try {
            $aceito = $this->provedor->registrar($rastreio->codigo);
        } catch (Throwable $e) {
            $rastreio->update(['erro' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        }

        if (! $aceito) {
            $rastreio->update(['erro' => 'O provedor recusou o código. Confira se foi colado certo.']);

            return;
        }

        $rastreio->update(['registrado_em' => now(), 'provedor' => $this->provedor->nome(), 'erro' => null]);
        $this->atualizar(collect([$rastreio]));
    }

    /**
     * Consulta e grava os eventos. Nunca lança: erro fica no registro.
     *
     * @param  Collection<int, RastreioInternacional>  $rastreios
     */
    public function atualizar(Collection $rastreios): int
    {
        $rastreios = $rastreios->filter(fn ($r) => $r->registrado_em);
        if (! $this->ligado() || $rastreios->isEmpty()) {
            return 0;
        }

        try {
            $dados = $this->provedor->consultar($rastreios->pluck('codigo')->unique()->values()->all());
        } catch (Throwable $e) {
            Log::warning('Rastreio internacional: consulta falhou', ['erro' => $e->getMessage()]);
            $rastreios->each(fn ($r) => $r->update(['erro' => mb_substr($e->getMessage(), 0, 500)]));

            return 0;
        }

        $atualizados = 0;
        foreach ($rastreios as $rastreio) {
            if (isset($dados[$rastreio->codigo])) {
                $rastreio->aplicar($dados[$rastreio->codigo]);
                $atualizados++;
            }
        }

        return $atualizados;
    }

    /** Notificação do provedor já validada. Devolve quantos registros mudaram. */
    public function aplicarNotificacao(array $payload): int
    {
        $lido = $this->provedor->lerNotificacao($payload);
        $total = 0;

        foreach ($lido['dados'] as $dados) {
            $rastreios = RastreioInternacional::query()->where('codigo', self::normalizar($dados->codigo))->get();
            foreach ($rastreios as $rastreio) {
                if ($lido['evento'] === 'TRACKING_STOPPED') {
                    $rastreio->update(['parado_em' => now()]);
                }
                $rastreio->aplicar($dados);
                $total++;
            }
        }

        return $total;
    }
}
