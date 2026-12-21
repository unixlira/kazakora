<?php

namespace App\Modules\Admin\Support\LowTicket;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checklist da página de vendas low ticket (Lira, 2026-12-21), na ordem do
 * vídeo do Guilherme Emanoel ("Eu Documentei a Criação de um Low Ticket do
 * Zero à Escala", 0:24): faixa "só hoje" → headline → mockup → o que recebe
 * → por que escolher → benefícios → bônus → exemplos em carrossel →
 * garantia de 7 dias → FAQ.
 *
 * A conferência é automática e por texto: baixa a página (só domínios nossos,
 * services.korachekout.paginas_permitidas) e procura cada seção pelos títulos
 * e palavras em espanhol/português. É um aviso, não um juiz: o ✘ diz onde
 * olhar.
 */
class ChecklistPaginaDeVendas
{
    public const SECOES = [
        'faixa' => ['Faixa no topo com prazo ("só hoje")', 'Uma barra no alto com prazo real: "Solo hoy", "Termina el 31/12", "Últimas horas".'],
        'headline' => ['Headline que vende a solução', 'Título principal com a transformação, sem a palavra PDF ("vende a solução, não o formato").'],
        'mockup' => ['Mockup do produto', 'Capa/mockup do material logo no começo.'],
        'recebe' => ['O que você recebe', 'Lista do que chega no e-mail: livro, módulos, quantidade.'],
        'porque' => ['Por que escolher / para quem é', 'Para quem é, o que muda, por que é diferente.'],
        'beneficios' => ['Benefícios', 'O que a pessoa consegue depois de usar.'],
        'bonus' => ['Bônus', 'Bônus com valor riscado; o bump não pode repetir um bônus.'],
        'exemplos' => ['Exemplos em carrossel', 'Páginas de dentro do material num carrossel com setas.'],
        'garantia' => ['Garantia de 7 dias', 'Garantia incondicional de 7 dias escrita na página.'],
        'faq' => ['Perguntas frequentes', 'FAQ respondendo as objeções (acesso, pagamento, formato).'],
    ];

    /**
     * @return array{url: string, ok: bool, erro: ?string, total: int, achadas: int, secoes: array<int, array{chave: string, nome: string, dica: string, ok: bool, evidencia: ?string}>}
     */
    public function conferir(string $url): array
    {
        $url = trim($url);
        if (! $this->permitida($url)) {
            return $this->falha($url, 'Só páginas nossas ('.implode(', ', $this->dominios()).') podem ser conferidas.');
        }

        return Cache::remember('lowticket:pagina:'.sha1($url), now()->addMinutes(10), function () use ($url) {
            try {
                $resposta = Http::timeout(15)->withHeaders(['User-Agent' => 'Mozilla/5.0 (KazaKora admin; conferencia de pagina)', 'Accept-Language' => 'es,pt;q=0.8'])
                    ->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['https']]])
                    ->get($url);
            } catch (Throwable $e) {
                return $this->falha($url, 'Não abriu a página: '.Str::limit($e->getMessage(), 120));
            }
            if (! $resposta->successful()) {
                return $this->falha($url, 'A página respondeu '.$resposta->status().'.');
            }

            return $this->analisar($url, (string) $resposta->body());
        });
    }

    /** Analisa o HTML já baixado (público para os testes). */
    public function analisar(string $url, string $html): array
    {
        $limpo = preg_replace('#<(script|style|noscript|svg)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $texto = $this->texto($limpo);
        // Topo = o que aparece antes do título principal (barra, faixa, cabeçalho).
        $posH1 = stripos($limpo, '<h1');
        $topo = $this->texto($posH1 !== false ? substr($limpo, 0, $posH1) : substr($limpo, 0, 3000));
        $titulos = [];
        preg_match_all('#<h([1-3])\b[^>]*>(.*?)</h\1>#is', $limpo, $m);
        foreach ($m[2] as $t) {
            $titulos[] = $this->texto($t);
        }
        preg_match_all('#<h1\b[^>]*>(.*?)</h1>#is', $limpo, $h1);
        $h1 = array_values(array_filter(array_map(fn ($t) => $this->texto($t), $h1[1])));
        preg_match_all('#<img\b[^>]*>#i', $limpo, $imgs);
        $imgs = $imgs[0];
        $tit = implode(' | ', $titulos);

        $achar = function (string $padrao, string $onde): ?string {
            if (preg_match('/'.$padrao.'/iu', $onde, $x, PREG_OFFSET_CAPTURE)) {
                $ini = max(0, $x[0][1] - 30);

                return trim(Str::limit(mb_strcut($onde, $ini, 160), 110));
            }

            return null;
        };

        // Nos títulos, a evidência é o próprio título que bateu (fica legível na tela).
        $titulo = function (string $padrao) use ($titulos): ?string {
            foreach ($titulos as $t) {
                if (preg_match('/'.$padrao.'/iu', $t)) {
                    return Str::limit($t, 110);
                }
            }

            return null;
        };

        $prazo = 'solo hoy|s[óo] hoje|s[óo]lo por hoy|hoy termina|termina (hoy|el|em|en)|hasta el \d|at[ée] (o dia|\d)|[úu]ltimas? horas|[úu]ltim[oa]s? d[íi]as|por tiempo limitado|por tempo limitado|oferta (v[áa]lida|termina|expira)|quedan \d|restam \d|cupos limitados|vagas limitadas|cierra (hoy|el)';
        $res = [
            'faixa' => $achar($prazo, $topo),
            'headline' => ($h1 && ! preg_match('/\bpdf\b/i', $h1[0])) ? Str::limit($h1[0], 110) : null,
            'mockup' => $this->mockup($imgs),
            'recebe' => $titulo('lo que recibes|todo lo que recibes|qu[ée] (vas a )?recib|qu[ée] incluye|incluye|o que voc[êe] recebe|o que vem|voc[êe] vai receber') ?? $achar('lo que recibes|qu[ée] incluye|o que voc[êe] recebe', $texto),
            'porque' => $titulo('por qu[ée]|para qui[ée]n|para quem|es para ti|[ée] para voc[êe]|diferente|s[íi], pero|m[ée]todo'),
            'beneficios' => $titulo('beneficios|benef[íi]cios|lo que cambia|o que muda|vas a lograr|lograr[áa]s|vai conseguir|resultados?') ?? $achar('beneficios|benef[íi]cios|lograr[áa]s|vas a poder', $texto),
            'bonus' => $titulo('bonos?|b[ôo]nus|regalos?|de regalo|brinde') ?? $achar('\bbonos?\b|\bb[ôo]nus\b', $texto),
            'exemplos' => $this->carrossel($limpo, $tit, count($imgs)),
            'garantia' => $achar('garant[íi]a[^.]{0,40}7 d[íi]as|7 d[íi]as[^.]{0,40}garant|7-day (money-back )?guarantee', $texto),
            'faq' => $titulo('preguntas frecuentes|perguntas frequentes|\bfaq\b|dudas frecuentes|d[úu]vidas') ?? (substr_count(strtolower($limpo), '<details') >= 3 ? 'Perguntas em blocos que abrem' : null),
        ];

        $secoes = [];
        foreach (self::SECOES as $chave => [$nome, $dica]) {
            $secoes[] = ['chave' => $chave, 'nome' => $nome, 'dica' => $dica, 'ok' => $res[$chave] !== null, 'evidencia' => $res[$chave]];
        }

        return [
            'url' => $url,
            'ok' => true,
            'erro' => null,
            'total' => count($secoes),
            'achadas' => count(array_filter($secoes, fn ($s) => $s['ok'])),
            'secoes' => $secoes,
        ];
    }

    public function permitida(string $url): bool
    {
        $partes = parse_url($url);
        if (($partes['scheme'] ?? '') !== 'https' || empty($partes['host']) || isset($partes['user']) || isset($partes['port'])) {
            return false;
        }
        $host = strtolower($partes['host']);
        foreach ($this->dominios() as $dominio) {
            if ($host === $dominio || str_ends_with($host, '.'.$dominio)) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    public function dominios(): array
    {
        return array_values(array_map('strtolower', (array) config('services.korachekout.paginas_permitidas', [])));
    }

    private function mockup(array $imgs): ?string
    {
        foreach (array_slice($imgs, 0, 12) as $img) {
            if (preg_match('/(mockup|mk-|capa|portada|cover|libro|livro|ebook|e-book|book|guia|gu[íi]a)/iu', $img)) {
                preg_match('/alt="([^"]*)"/i', $img, $alt);

                return Str::limit(html_entity_decode($alt[1] ?? 'imagem da capa'), 80);
            }
        }

        return null;
    }

    private function carrossel(string $html, string $titulos, int $imagens): ?string
    {
        if (preg_match('/(carrusel|carousel|swiper|slick|splide|glide|scroll-snap|data-slide)/i', $html, $m)) {
            return 'Carrossel na página ('.$m[1].')';
        }
        if ($imagens >= 4 && preg_match('/(mira por dentro|por dentro|ejemplos|exemplos|muestra|amostra|vista previa)/iu', $titulos, $m)) {
            return 'Seção "'.$m[1].'" com '.$imagens.' imagens';
        }

        return null;
    }

    private function texto(string $html): string
    {
        $t = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</div>', '</li>'], [' <br', ' </p>', ' </div>', ' </li>'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    private function falha(string $url, string $erro): array
    {
        return ['url' => $url, 'ok' => false, 'erro' => $erro, 'total' => count(self::SECOES), 'achadas' => 0, 'secoes' => []];
    }
}
