<?php

namespace App\Modules\Catalog\Models;

use App\Models\User;
use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Support\NomeBrasileiro;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Review extends Model
{
    protected $fillable = [
        'user_id',
        'product_id',
        'rating',
        'comment',
        'comentario_original',
        'ocultar_nome',
        'seller_reply',
        'seller_replied_at',
        'seller_reply_attempted_at',
        'seller_reply_status',
        'seller_reply_template',
        'seller_reply_error',
        'seller_reply_payload',
        'reviewer_name',
        'uf',
        'channel',
        'external_id',
    ];

    /**
     * `channel`/`external_id` só existem pra controle interno do admin (de
     * qual marketplace veio) — pedido explícito 2026-08-16 pra NÃO
     * identificar a plataforma pro público na loja. Escondido por padrão em
     * toda serialização (inclusive props do Inertia pro storefront);
     * AdminReviewController usa ->makeVisible() explicitamente nas telas
     * internas de avaliações.
     */
    protected $hidden = [
        'channel',
        'external_id',
        'seller_reply',
        'seller_replied_at',
        'seller_reply_attempted_at',
        'seller_reply_status',
        'seller_reply_template',
        'seller_reply_error',
        'seller_reply_payload',
        // Apelido e texto como vieram do canal (ver AnonimizaAvaliacao).
        'nome_original',
        'comentario_original',
        // Pedido da avaliação feita pelo link pós-entrega (PedidoDeAvaliacao).
        'order_id',
    ];

    protected $appends = ['reviewer_display_name', 'origem_publica', 'compra_verificada', 'de_outra_loja'];

    /**
     * Plano da página de produto (pedido do Lira 04/12/2026, T1.7): a loja só mostra
     * avaliação com origem conhecida (pedido do site, conta do site ou importada com o
     * id do canal). Sem nada disso, fica fora da lista, da nota e da contagem.
     */
    public function scopeComOrigem(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('order_id')->orWhereNotNull('user_id')
            ->orWhereNotNull('external_id'));
    }

    /** Avaliação do mesmo modelo trazida da página de outro vendedor (canal "outra_loja" ou a marca outra_loja). */
    public function getDeOutraLojaAttribute(): bool
    {
        return (bool) $this->getAttribute('outra_loja') || $this->getAttribute('channel') === 'outra_loja';
    }

    /** Nome do canal para o selo da página: Site, Shopee, Mercado Livre, AliExpress, Amazon ou TikTok. */
    public function getOrigemPublicaAttribute(): ?string
    {
        if ($this->getAttribute('order_id') || $this->getAttribute('user_id')) {
            return 'Site';
        }
        if (filled($this->getAttribute('origem_loja'))) {
            return (string) $this->getAttribute('origem_loja');
        }
        $texto = strtolower((string) $this->getAttribute('channel').' '.strtok((string) $this->external_id, ':'));

        return match (true) {
            str_contains($texto, 'shopee') => 'Shopee',
            str_contains($texto, 'mercado') || preg_match('/(^|\s)ml(\s|$)/', $texto) === 1 => 'Mercado Livre',
            str_contains($texto, 'aliexpress') => 'AliExpress',
            str_contains($texto, 'amazon') => 'Amazon',
            str_contains($texto, 'tiktok') => 'TikTok',
            default => null,
        };
    }

    /** "Compra verificada" só para compra na KazaKora (site ou loja dela no canal), nunca para avaliação de outro vendedor. */
    public function getCompraVerificadaAttribute(): bool
    {
        return $this->origem_publica !== null && ! $this->de_outra_loja;
    }

    /**
     * A página do produto guarda vendidos e avaliações 10 min em cache
     * (CatalogController, tarefa 3878): avaliação nova, editada ou apagada
     * limpa o cache do produto avaliado e do produto pai.
     */
    protected static function booted(): void
    {
        $limparCache = function (Review $review) {
            $ids = array_filter([$review->product_id, Product::query()->whereKey($review->product_id)->value('parent_product_id')]);
            foreach ($ids as $id) {
                Cache::forget(CatalogController::chaveCacheDoProduto((int) $id));
            }
        };

        static::saved($limparCache);
        static::deleted($limparCache);
    }

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'ocultar_nome' => 'boolean',
            'seller_replied_at' => 'datetime',
            'seller_reply_attempted_at' => 'datetime',
            'seller_reply_payload' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Texto a partir do qual a avaliação conta como "com comentário" na ordem da vitrine. */
    public const TEXTO_MINIMO_VITRINE = 15;

    /**
     * Ordem das avaliações na página do produto (KazaKora e API da FerraKora).
     * Pedido 2026-10-20: com foto/vídeo primeiro e, em cada grupo, da mais recente
     * para a mais antiga, sem olhar a nota. Campanha do Compressor (30/11/2026):
     * dentro do grupo com foto, a que também tem comentário vem antes da que é só
     * foto, para o visitante do anúncio ver primeiro a prova completa
     * ("Muito bom, funciona todas as funções" + foto) e não um quadro vazio.
     */
    public function scopeOrdemDaVitrine(Builder $query): Builder
    {
        $minimo = self::TEXTO_MINIMO_VITRINE;

        return $query
            ->withCount('images')
            ->orderByRaw("(images_count > 0 and length(coalesce(comment, '')) >= {$minimo}) desc")
            ->orderByRaw('images_count > 0 desc')
            ->latest()
            ->orderByDesc('id');
    }

    /**
     * Trechos que marcam a avaliação como reclamação, mesmo com nota alta (Power Bank, 06/12/2026:
     * "não carrega nada" com 5 estrelas e "Não recomendo" apareciam em destaque). Em minúsculas;
     * com e sem acento porque o SQLite dos testes não ignora acento como o MySQL.
     * Busca com LIKE no banco: sem expressão regular (o PCRE da produção é o 10.39).
     */
    public const TRECHOS_NEGATIVOS = [
        'não carrega', 'nao carrega', 'não carregou', 'nao carregou', 'não está carregando', 'nao esta carregando',
        'não recomendo', 'nao recomendo', 'descarrega', 'fraco', 'lento', 'não funciona', 'nao funciona',
        'parou de funcionar', 'defeito', 'quebrou', 'péssimo', 'pessimo', 'horrível', 'horrivel',
        'não gostei', 'nao gostei', 'decepcion', 'arrependi', 'a desejar', 'não consegue', 'nao consegue',
        'não chega', 'nao chega', 'ruim',
        // "Pena que não mostra o quanto ainda tem de bateria" (Power Bank 10/12/2026): ressalva não vai para o destaque.
        'pena que',
    ];

    /** O texto tem reclamação (TRECHOS_NEGATIVOS)? Mesmo critério do boasPrimeiro(), em PHP e sem regex. */
    public static function temReclamacao(?string $texto): bool
    {
        $texto = mb_strtolower((string) $texto);
        foreach (self::TRECHOS_NEGATIVOS as $trecho) {
            if (str_contains($texto, $trecho)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Boas primeiro na página da KazaKora (pedido do Lira 06/12/2026): da nota maior para a menor e,
     * na mesma nota, as sem reclamação no texto antes das com reclamação. Nada é escondido nem apagado;
     * vem antes do ordemDaVitrine(), que continua decidindo dentro de cada grupo (foto + texto, foto, data).
     */
    public function scopeBoasPrimeiro(Builder $query): Builder
    {
        $condicoes = implode(' or ', array_fill(0, count(self::TRECHOS_NEGATIVOS), "lower(coalesce(comment, '')) like ?"));

        return $query
            ->orderByDesc('rating')
            ->orderByRaw("case when {$condicoes} then 1 else 0 end", array_map(fn ($t) => '%'.$t.'%', self::TRECHOS_NEGATIVOS));
    }

    public function images(): HasMany
    {
        return $this->hasMany(ReviewImage::class)->orderBy('position');
    }

    /**
     * Nome real do usuário do site quando a avaliação foi feita por lá, ou
     * o nome/apelido devolvido pelo canal quando importada — mesmo fallback
     * final ("Cliente KazaKora") já usado antes desta feature existir, só
     * centralizado aqui em vez de repetido em cada tela do storefront.
     */
    public function getReviewerDisplayNameAttribute(): string
    {
        // Nome oculto a pedido do cliente (pedido 2026-10-20).
        if ($this->ocultar_nome) {
            return 'Cliente KazaKora';
        }

        if ($this->user) {
            return $this->user->name;
        }

        // Avaliação importada (de outra loja ou de canal) sem autor, gravada como
        // "Comprador de outra loja" ou com apelido mascarado ("s***a") mostra um
        // nome sorteado pelo id: o mesmo para a mesma avaliação (pedidos 20 e
        // 22/10). Não depende de outra_loja: em 22/10 o campo estava zerado e a
        // tela caía no "Cliente KazaKora". O banco continua com o texto original.
        $nome = trim((string) $this->reviewer_name);
        $importada = $this->getAttribute('outra_loja') || $this->getAttribute('origem_loja') || $this->external_id;

        if ($importada && ($nome === '' || $nome === 'Comprador de outra loja' || str_contains($nome, '***'))) {
            return NomeBrasileiro::gerar($this->getKey() ?? $this->external_id);
        }

        return $nome !== '' ? $this->reviewer_name : 'Cliente KazaKora';
    }
}
