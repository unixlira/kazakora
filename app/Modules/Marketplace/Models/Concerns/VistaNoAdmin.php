<?php

namespace App\Modules\Marketplace\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "Vista" das conversas de marketplace no admin (pedido do Lira 09/12/2026).
 *
 * nao_lidas é o número que o marketplace manda (Shopee/TikTok) ou que o sync
 * da Amazon soma; o sync sobrescreve a cada 2 min, então zerar só ele não
 * apagava o alerta. A equipe marca a conversa como vista: visto_ate guarda a
 * data da última mensagem naquele momento. A conversa só volta a contar
 * quando o marketplace traz mensagem mais nova que isso. Tudo interno, nada
 * é enviado para a API do marketplace.
 */
trait VistaNoAdmin
{
    /** Não vista pela equipe: tem não lida no marketplace e nada visto depois da última mensagem. */
    public function scopeComNaoLidas(Builder $query): Builder
    {
        return $query->where('nao_lidas', '>', 0)
            ->where(fn ($q) => $q->whereNull('visto_ate')->orWhereColumn('ultima_mensagem_em', '>', 'visto_ate'));
    }

    /** Não lida no próprio marketplace (o que o sync usa), sem olhar o "vista" do admin. */
    public function scopeNaoLidasNoMarketplace(Builder $query): Builder
    {
        return $query->where('nao_lidas', '>', 0);
    }

    /** Ordenação "não vistas primeiro", igual ao scopeComNaoLidas. */
    public static function ordemNaoVistasPrimeiro(): string
    {
        return 'case when nao_lidas > 0 and (visto_ate is null or ultima_mensagem_em > visto_ate) then 1 else 0 end desc';
    }

    public function vistaPelaEquipe(): bool
    {
        return $this->visto_ate !== null
            && ($this->ultima_mensagem_em === null || $this->ultima_mensagem_em->lte($this->visto_ate));
    }

    /** Contador que a tela mostra: 0 depois de vista, até chegar mensagem nova. */
    public function naoVistas(): int
    {
        return $this->vistaPelaEquipe() ? 0 : (int) $this->nao_lidas;
    }

    public function marcarVista(?int $userId = null): void
    {
        $this->forceFill([
            'nao_lidas' => 0,
            'visto_em' => now(),
            'visto_ate' => $this->ultima_mensagem_em ?? now(),
            'visto_por_user_id' => $userId,
        ])->save();
    }

    /** Marca como vistas todas as não vistas da consulta. Devolve quantas. */
    public static function marcarTodasVistas(Builder $query, ?int $userId = null): int
    {
        $ids = (clone $query)->comNaoLidas()->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        $base = fn () => static::query()->whereIn('id', $ids);
        $dados = ['nao_lidas' => 0, 'visto_em' => now(), 'visto_por_user_id' => $userId];
        $base()->whereNotNull('ultima_mensagem_em')->update($dados + ['visto_ate' => DB::raw('ultima_mensagem_em')]);
        $base()->whereNull('ultima_mensagem_em')->update($dados + ['visto_ate' => now()]);

        return $ids->count();
    }
}
