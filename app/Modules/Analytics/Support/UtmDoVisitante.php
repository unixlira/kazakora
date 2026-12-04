<?php

namespace App\Modules\Analytics\Support;

use App\Http\Middleware\TrackSiteVisit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Origem da venda (T0.3, 04/12/2026): as UTMs e o fbclid da visita que trouxe
 * o cliente ficam 30 dias no cookie kazakora_utm e vão para o pedido
 * (orders.utm_*), para o admin ver a campanha e o anúncio de cada venda.
 *
 * - Grava só quando a URL traz alguma UTM ou fbclid (TrackSiteVisit, GET de
 *   página da loja). A última origem substitui a anterior (último clique).
 * - O checkout no seguro.<loja> recebe o cookie pela passagem (CheckoutSeguro).
 * - Sem cookie, o fbclid guardado na sessão (TrackSiteVisit::SESSAO_FBCLID)
 *   ainda vai para o pedido.
 * - Nenhum dado pessoal: nomes de campanha e o código do clique.
 */
class UtmDoVisitante
{
    public const COOKIE = 'kazakora_utm';

    /** 30 dias. */
    public const DURACAO_MINUTOS = 60 * 24 * 30;

    /** Campo → tamanho máximo (o mesmo da coluna em orders). */
    public const CAMPOS = [
        'utm_source' => 100,
        'utm_medium' => 100,
        'utm_campaign' => 255,
        'utm_content' => 255,
        'utm_term' => 255,
    ];

    /** Guarda a origem da URL atual no cookie, se houver UTM ou fbclid. */
    public static function guardar(Request $request): void
    {
        $origem = self::daUrl($request->query());
        if ($origem === null) {
            return;
        }

        $valor = json_encode($origem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Cookie::queue(Cookie::make(self::COOKIE, $valor, self::DURACAO_MINUTOS, null, null, null, true, false, 'lax'));
        $request->cookies->set(self::COOKIE, $valor);
    }

    /**
     * UTMs e fbclid da query string, já limpos; null se não tem nenhum.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, string>|null
     */
    public static function daUrl(array $query): ?array
    {
        $origem = [];
        foreach (self::CAMPOS as $campo => $limite) {
            if (($valor = self::limpar($query[$campo] ?? null, $limite)) !== null) {
                $origem[$campo] = $valor;
            }
        }

        if (($fbclid = self::fbclidValido($query['fbclid'] ?? null)) !== null) {
            $origem['fbclid'] = $fbclid;
        }

        if ($origem === []) {
            return null;
        }

        $origem['em'] = now()->toIso8601String();

        return $origem;
    }

    /**
     * Colunas do pedido com a origem guardada (todas presentes, null quando falta).
     *
     * @return array{utm_source: ?string, utm_medium: ?string, utm_campaign: ?string, utm_content: ?string, utm_term: ?string, fbclid: ?string, utm_capturado_em: ?string}
     */
    public static function paraPedido(Request $request): array
    {
        $guardado = self::doCookie($request);

        $colunas = [];
        foreach (self::CAMPOS as $campo => $limite) {
            $colunas[$campo] = self::limpar($guardado[$campo] ?? null, $limite);
        }

        $fbclidSessao = $request->hasSession() ? data_get($request->session()->get(TrackSiteVisit::SESSAO_FBCLID), 'valor') : null;
        $colunas['fbclid'] = self::fbclidValido($guardado['fbclid'] ?? null) ?? self::fbclidValido($fbclidSessao);

        $em = $guardado['em'] ?? null;
        $colunas['utm_capturado_em'] = is_string($em) && strtotime($em) !== false ? date('Y-m-d H:i:s', strtotime($em)) : null;

        return $colunas;
    }

    /** @return array<string, mixed> */
    private static function doCookie(Request $request): array
    {
        $valor = $request->cookie(self::COOKIE);
        if (! is_string($valor) || $valor === '' || strlen($valor) > 3000) {
            return [];
        }

        $dados = json_decode($valor, true);

        return is_array($dados) ? $dados : [];
    }

    private static function limpar(mixed $valor, int $limite): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $limpo = trim(strip_tags($valor));

        return $limpo !== '' ? Str::limit($limpo, $limite, '') : null;
    }

    private static function fbclidValido(mixed $valor): ?string
    {
        return is_string($valor) && preg_match('/^[A-Za-z0-9_\-]{10,500}$/', $valor) === 1 ? $valor : null;
    }
}
