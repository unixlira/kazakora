<?php

namespace App\Modules\Checkout\Rastreio;

use Illuminate\Http\Request;

/**
 * Provedor de rastreio internacional (28/11/2026). Hoje o 17TRACK; a API
 * oficial do AliExpress Dropshipping entra depois implementando esta mesma
 * interface (e trocando o bind no AppServiceProvider).
 *
 * Regras: desligado (sem chave) nunca chama nada; erro de rede/API vira
 * exceção só em registrar() (o job tenta de novo) e nunca chega à tela.
 */
interface ProvedorDeRastreio
{
    /** Nome curto gravado em rastreios_internacionais.provedor. */
    public function nome(): string;

    /** Tem credencial configurada. */
    public function ligado(): bool;

    /**
     * Registra o código para acompanhamento. true = registrado (ou já estava).
     * false = recusado de vez (código inválido). Exceção = tentar de novo.
     */
    public function registrar(string $codigo): bool;

    /**
     * Consulta vários códigos de uma vez.
     *
     * @param  list<string>  $codigos
     * @return array<string, DadosDoRastreio> só os que vieram
     */
    public function consultar(array $codigos): array;

    /** A notificação (webhook) veio mesmo do provedor. */
    public function notificacaoValida(Request $request): bool;

    /**
     * Lê a notificação já validada.
     *
     * @return array{evento: ?string, dados: list<DadosDoRastreio>}
     */
    public function lerNotificacao(array $payload): array;
}
