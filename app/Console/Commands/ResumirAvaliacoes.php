<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use App\Modules\WhatsApp\Models\GeminiUsageLog;
use App\Modules\WhatsApp\Services\GeminiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Resumo das avaliações" da página do produto (pedido do Lira 01/12/2026):
 * um parágrafo curto escrito pelo Gemini a partir das avaliações reais do
 * produto e das variações. Sem resposta da IA nada é gravado e a caixa não
 * aparece na página; nunca entra texto inventado.
 *
 *   php artisan avaliacoes:resumir 653            resume o produto 653
 *   php artisan avaliacoes:resumir --todos         produtos pai sem resumo, com 5+ avaliações
 *   php artisan avaliacoes:resumir 653 --texto="..."  grava o texto revisado à mão
 *   php artisan avaliacoes:resumir 653 --limpar    apaga o resumo
 */
class ResumirAvaliacoes extends Command
{
    protected $signature = 'avaliacoes:resumir
        {produtos?* : Ids dos produtos (o pai; variação vira o pai)}
        {--todos : Produtos pai sem resumo e com pelo menos --minimo avaliações}
        {--minimo=5 : Avaliações com texto necessárias para resumir}
        {--texto= : Grava este texto em vez de pedir à IA}
        {--limpar : Apaga o resumo}
        {--forcar : Refaz mesmo quando já há resumo}';

    protected $description = 'Escreve o resumo das avaliações reais de cada produto';

    private const INSTRUCOES = 'Você resume avaliações reais de clientes de uma loja online brasileira. '
        .'Escreva em português do Brasil UM parágrafo de 2 ou 3 frases (no máximo 320 caracteres), em terceira pessoa '
        .'("Quem comprou...", "Os clientes..."), só com o que as avaliações dizem. Cite elogios que se repetem e, se houver, '
        .'as reclamações que aparecem. Não invente números, prazos ou características, não cite lojas, marketplaces, marcas '
        .'nem nomes de clientes, não use emojis, aspas ou listas. Responda só com o parágrafo.';

    public function handle(GeminiClient $gemini): int
    {
        $produtos = $this->produtos();
        if ($produtos->isEmpty()) {
            $this->warn('Nenhum produto para resumir.');

            return self::SUCCESS;
        }

        foreach ($produtos as $produto) {
            if ($this->option('limpar')) {
                $this->gravar($produto, null);
                $this->info("#{$produto->id}: resumo apagado.");

                continue;
            }

            if (filled($produto->resumo_avaliacoes) && ! $this->option('forcar') && ! filled($this->option('texto'))) {
                $this->line("#{$produto->id}: já tem resumo (use --forcar).");

                continue;
            }

            if (filled($this->option('texto'))) {
                $this->gravar($produto, trim((string) $this->option('texto')));
                $this->info("#{$produto->id}: resumo gravado.");

                continue;
            }

            $comentarios = Review::query()
                ->whereIn('product_id', Product::query()->where('id', $produto->id)->orWhere('parent_product_id', $produto->id)->select('id'))
                ->whereNotNull('comment')
                ->whereRaw("length(trim(comment)) >= 10")
                ->latest()
                ->limit(120)
                ->get(['rating', 'comment']);

            if ($comentarios->count() < (int) $this->option('minimo')) {
                $this->line("#{$produto->id}: só {$comentarios->count()} avaliações com texto, sem resumo.");

                continue;
            }

            $pedido = "Produto: {$produto->name}\nAvaliações (nota e texto):\n"
                .$comentarios->map(fn (Review $r) => "- {$r->rating}/5: ".mb_substr(trim((string) $r->comment), 0, 400))->implode("\n");

            try {
                $texto = trim($gemini->generate((string) config('services.gemini.chat_model'), [['role' => 'user', 'parts' => [['text' => $pedido]]]], self::INSTRUCOES, 4096, GeminiUsageLog::PURPOSE_REVIEW));
            } catch (Throwable $e) {
                $this->error("#{$produto->id}: a IA não respondeu (".mb_substr($e->getMessage(), 0, 160).'). Nada gravado.');

                continue;
            }

            $texto = trim($texto, " \n\"'“”");
            if ($texto === '' || mb_strlen($texto) > 600) {
                $this->error("#{$produto->id}: resposta fora do formato. Nada gravado.");

                continue;
            }

            $this->gravar($produto, $texto);
            $this->info("#{$produto->id}: {$texto}");
        }

        return self::SUCCESS;
    }

    private function produtos()
    {
        if ($this->option('todos')) {
            return Product::query()
                ->whereNull('parent_product_id')
                ->when(! $this->option('forcar'), fn ($q) => $q->whereNull('resumo_avaliacoes'))
                ->whereHas('reviews', null, '>=', (int) $this->option('minimo'))
                ->get();
        }

        return Product::query()->whereIn('id', (array) $this->argument('produtos'))->get()
            ->map(fn (Product $p) => $p->parent_product_id ? Product::find($p->parent_product_id) : $p)
            ->filter()
            ->unique('id')
            ->values();
    }

    private function gravar(Product $produto, ?string $texto): void
    {
        $produto->forceFill(['resumo_avaliacoes' => $texto])->saveQuietly();
        Cache::forget(CatalogController::chaveCacheDoProduto($produto->id));
    }
}
