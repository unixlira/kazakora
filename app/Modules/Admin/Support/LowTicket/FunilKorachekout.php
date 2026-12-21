<?php

namespace App\Modules\Admin\Support\LowTicket;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Funil de um produto do korachekout (Lira, 2026-12-21), lido do catálogo
 * dele em modo só leitura: secure/app/catalogo.php + catalogo_infoprodutos.php
 * (o preço cobrado sai de lá). O catálogo é PHP com funções globais
 * (catalogo(), produto(), usd()…), então roda num processo PHP separado que
 * só imprime o JSON — nada do korachekout é carregado no admin.
 *
 * Como cada peça do funil é reconhecida (convenção do gerar_catalogo_infoprodutos.py):
 *   entrada  = o produto escolhido;
 *   completa = <produto>-completo (a 2ª oferta da página, a de US$ 15 no vídeo);
 *   popup    = <produto>-completo-especial (a completa com desconto para quem escolhe a entrada);
 *   bumps    = os 'bumps' do produto;
 *   upsell   = a oferta-filha mais cara (mesmo prefixo ou banner_tema do produto), sem "especial";
 *   downsell = a "especial" do upsell, senão a oferta-filha mais barata.
 */
class FunilKorachekout
{
    /** @return array<string, array>|null catálogo inteiro, ou null se não deu para ler */
    public function catalogo(): ?array
    {
        $dir = rtrim((string) config('services.korachekout.caminho'), '/');
        $arquivo = $dir.'/secure/app/catalogo.php';
        if (! is_readable($arquivo)) {
            return null;
        }

        return Cache::remember('lowticket:korachekout:'.md5($dir.filemtime($arquivo).@filemtime($dir.'/secure/app/catalogo_infoprodutos.php')), now()->addMinutes(10), function () use ($dir) {
            $codigo = 'error_reporting(0); define("KC_SECURE", '.var_export($dir.'/secure', true).');'
                .'$i = '.var_export($dir.'/secure/app/catalogo_infoprodutos.php', true).'; if (is_file($i)) require $i;'
                .'require '.var_export($dir.'/secure/app/catalogo.php', true).';'
                .'echo json_encode(catalogo(), JSON_UNESCAPED_UNICODE);';
            try {
                $php = (new PhpExecutableFinder)->find(false) ?: 'php';
                $processo = new Process([$php, '-r', $codigo]);
                $processo->setTimeout(15);
                $processo->run();
                $dados = json_decode($processo->getOutput(), true);
            } catch (Throwable) {
                return null;
            }

            return is_array($dados) ? $dados : null;
        });
    }

    /** Produtos principais (os que não são oferta-filha de outro), para escolher na tela. */
    public function principais(?array $catalogo = null): array
    {
        $catalogo ??= $this->catalogo() ?? [];
        $lista = [];
        foreach ($catalogo as $slug => $p) {
            if (empty($p['ativo']) || $this->paiDe((string) $slug, $catalogo) !== null) {
                continue;
            }
            $lista[] = ['slug' => (string) $slug, 'nome' => (string) ($p['nome'] ?? $slug), 'preco' => ((int) ($p['preco'] ?? 0)) / 100, 'moeda' => strtoupper((string) ($p['moeda'] ?? 'usd'))];
        }
        usort($lista, fn ($a, $b) => strcmp($a['nome'], $b['nome']));

        return $lista;
    }

    /**
     * @return array{slug: string, nome: string, moeda: string, garantiaDias: ?int, etapas: array, faltando: string[], ticket: array}|null
     */
    public function funil(string $slug, ?array $catalogo = null): ?array
    {
        $catalogo ??= $this->catalogo() ?? [];
        $p = $catalogo[$slug] ?? null;
        if (! $p) {
            return null;
        }
        $filhos = [];
        foreach ($catalogo as $k => $c) {
            if ($k !== $slug && ! empty($c['ativo']) && $this->paiDe((string) $k, $catalogo) === $slug) {
                $filhos[(string) $k] = $c;
            }
        }
        $preco = fn (?array $c) => $c ? ((int) ($c['preco'] ?? 0)) / 100 : null;
        $completa = $filhos[$slug.'-completo'] ?? null;
        $popup = $filhos[$slug.'-completo-especial'] ?? null;
        $resto = array_diff_key($filhos, array_flip([$slug.'-completo', $slug.'-completo-especial']));
        $upsellSlug = null;
        foreach ($resto as $k => $c) {
            if (! str_contains($k, 'especial') && ($upsellSlug === null || $preco($c) > $preco($resto[$upsellSlug]))) {
                $upsellSlug = $k;
            }
        }
        $downsellSlug = $upsellSlug && isset($resto[$upsellSlug.'-especial']) ? $upsellSlug.'-especial' : null;
        if (! $downsellSlug) {
            foreach ($resto as $k => $c) {
                if ($k !== $upsellSlug && ($downsellSlug === null || $preco($c) < $preco($resto[$downsellSlug]))) {
                    $downsellSlug = $k;
                }
            }
        }
        $bumps = $p['bumps'] ?? (! empty($p['bump']) ? [$p['bump']] : []);
        $nomeBump = fn (array $b) => is_array($b['nome'] ?? null) ? (string) ($b['nome']['es'] ?? reset($b['nome'])) : (string) ($b['nome'] ?? $b['id'] ?? 'Bump');

        $etapa = fn (string $chave, string $rotulo, ?string $s, ?array $c, string $dica) => [
            'chave' => $chave, 'rotulo' => $rotulo, 'ok' => $c !== null, 'slug' => $s,
            'nome' => $c ? (string) ($c['nome'] ?? $s) : null, 'preco' => $preco($c), 'dica' => $dica,
        ];
        $etapas = [
            $etapa('entrada', 'Preço de entrada', $slug, $p, 'A oferta barata que valida (US$ 5 no vídeo).'),
            $etapa('completa', 'Oferta completa na página', $completa ? $slug.'-completo' : null, $completa, 'A 2ª opção da página, com bônus e preço âncora (US$ 15 no vídeo).'),
            $etapa('popup', 'Popup de upgrade', $popup ? $slug.'-completo-especial' : null, $popup, 'Quem clica na entrada vê a completa com desconto (US$ 7,50 no vídeo).'),
            [
                'chave' => 'bumps', 'rotulo' => 'Order bumps (3 ou mais)', 'ok' => count($bumps) >= 3, 'slug' => null,
                'nome' => count($bumps).' no checkout', 'preco' => array_sum(array_map(fn ($b) => ((int) ($b['preco'] ?? 0)) / 100, $bumps)),
                'dica' => 'Complementam, não repetem o bônus; em escadinha de preço.',
                'itens' => array_map(fn ($b) => ['nome' => $nomeBump($b), 'preco' => ((int) ($b['preco'] ?? 0)) / 100], $bumps),
            ],
            $etapa('upsell', 'Upsell', $upsellSlug, $upsellSlug ? $resto[$upsellSlug] : null, 'O próximo nível, não mais do mesmo (US$ 27 no vídeo). Converter 10–30% é muito bom.'),
            $etapa('downsell', 'Downsell', $downsellSlug, $downsellSlug ? $resto[$downsellSlug] : null, 'O mesmo upsell mais barato para quem recusou (US$ 17 no vídeo).'),
        ];

        $faltando = array_values(array_map(fn ($e) => $e['rotulo'], array_filter($etapas, fn ($e) => ! $e['ok'])));
        $garantia = isset($p['garantia_dias']) ? (int) $p['garantia_dias'] : null;
        if ($garantia !== 7) {
            $faltando[] = 'Garantia de 7 dias no checkout';
        }

        $entrada = (float) $preco($p);
        $somaBumps = (float) $etapas[3]['preco'];
        $upsell = (float) ($etapas[4]['preco'] ?? 0);
        $topo = max($entrada, (float) ($preco($completa) ?? 0));

        return [
            'slug' => $slug,
            'nome' => (string) ($p['nome'] ?? $slug),
            'moeda' => strtoupper((string) ($p['moeda'] ?? 'usd')),
            'garantiaDias' => $garantia,
            'etapas' => $etapas,
            'faltando' => $faltando,
            'ticket' => [
                'entrada' => $entrada,
                'maximo' => round($topo + $somaBumps + $upsell, 2),
                'upsell10' => round($entrada + 0.10 * $upsell, 2),
                'upsell30' => round($entrada + 0.30 * $upsell, 2),
            ],
        ];
    }

    /** Produto-pai de uma oferta-filha (upsell, downsell, completa), ou null se é principal. */
    public function paiDe(string $slug, array $catalogo): ?string
    {
        $tema = (string) ($catalogo[$slug]['banner_tema'] ?? '');
        if ($tema !== '' && $tema !== $slug && isset($catalogo[$tema]) && $this->paiDe($tema, $catalogo) === null) {
            return $tema;
        }
        $melhor = null;
        foreach (array_keys($catalogo) as $outro) {
            $outro = (string) $outro;
            if ($outro !== $slug && str_starts_with($slug, $outro.'-') && ($melhor === null || strlen($outro) < strlen($melhor))) {
                $melhor = $outro;
            }
        }

        return $melhor;
    }
}
