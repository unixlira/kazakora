<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\WhatsApp\Models\WhatsAppPushInscricao;
use App\Modules\WhatsApp\Support\AvisoNoCelular;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * App de celular das conversas do WhatsApp (PWA, pedido do Lira 29/11/2026).
 * A tela fica em WhatsAppInboxController::app(); aqui ficam o manifesto, o
 * service worker e a inscrição do aparelho no aviso de mensagem nova.
 */
class WhatsAppAppController extends Controller
{
    public const ESCOPO = '/admin/app/whatsapp';

    /** Manifesto do app instalável. Público: não tem dado nenhum. */
    public function manifesto(): JsonResponse
    {
        $escopo = request()->is('kora-zap/*') ? '/kora-zap' : self::ESCOPO;
        $icone = fn (string $arquivo, int $tamanho, string $proposito) => [
            'src' => ($escopo === '/kora-zap' ? '/kora-zap/icons/' : '/images/app-whatsapp/').$arquivo,
            'sizes' => "{$tamanho}x{$tamanho}",
            'type' => 'image/png',
            'purpose' => $proposito,
        ];

        return response()->json([
            'id' => $escopo === '/kora-zap' ? $escopo.'/' : $escopo,
            'name' => 'Kora Zap: WhatsApp KazaKora e FerraKora',
            'short_name' => 'Kora Zap',
            'description' => 'Conversas do WhatsApp da KazaKora e da FerraKora no celular, com aviso de mensagem nova.',
            'lang' => 'pt-BR',
            'start_url' => $escopo === '/kora-zap' ? $escopo.'/' : $escopo,
            'scope' => $escopo === '/kora-zap' ? $escopo.'/' : $escopo,
            'display' => 'standalone',
            'orientation' => 'portrait',
            'background_color' => '#F2691C',
            'theme_color' => '#008069',
            'icons' => [
                $icone('icon-192.png', 192, 'any'),
                $icone('icon-512.png', 512, 'any'),
                $icone('icon-maskable-192.png', 192, 'maskable'),
                $icone('icon-maskable-512.png', 512, 'maskable'),
            ],
        ], 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Service worker. Servido por aqui (e não de public/) para valer só no
     * escopo do app: não toca na loja, no checkout nem no resto do painel.
     */
    public function serviceWorker(): Response
    {
        $codigo = (string) file_get_contents(resource_path('pwa/whatsapp-sw.js'));
        $escopo = request()->is('kora-zap/*') ? '/kora-zap' : self::ESCOPO;
        if ($escopo === '/kora-zap') {
            $codigo = str_replace(['/admin/app/whatsapp', '/images/app-whatsapp/', '/build/assets/', 'kora-zap-v1'], ['/kora-zap', '/kora-zap/icons/', '/kora-zap/build/assets/', 'kora-zap-v5'], $codigo);
            // Legacy push payload is shared with the panel. Rebase only in this worker.
            $codigo = str_replace('const titulo = dados.title', "dados.url = typeof dados.url === 'string' ? dados.url.replace(/^\\/admin\\/app\\/whatsapp(?=[?#]|$)/, '/kora-zap') : '/kora-zap';\n    dados.icon = '/kora-zap/icons/icon-192.png';\n    dados.badge = '/kora-zap/icons/badge-96.png';\n    const titulo = dados.title", $codigo);
        }

        return response($codigo, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => $escopo === '/kora-zap' ? $escopo.'/' : $escopo,
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }

    /** Liga o aviso neste aparelho (ou renova a inscrição dele). */
    public function inscrever(Request $request): JsonResponse
    {
        if (! AvisoNoCelular::ativo()) {
            return response()->json(['message' => 'Aviso no celular ainda não configurado no servidor.'], 503);
        }

        // Validator manual: no admin o Laravel só responde JSON em api/*.
        $validator = Validator::make($request->all(), [
            'endpoint' => ['required', 'string', 'url:https', 'max:2000', function ($attribute, $value, $fail) {
                // O servidor fará HTTP para este endereço: não aceitar URLs internas
                // nem hosts arbitrários fornecidos pelo navegador.
                $url = parse_url($value);
                $host = strtolower((string) ($url['host'] ?? ''));
                if (! in_array($host, ['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true)
                    || isset($url['user']) || isset($url['pass'])
                    || (isset($url['port']) && $url['port'] !== 443)) {
                    $fail('Serviço de push não permitido.');
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:200'],
            'keys.auth' => ['required', 'string', 'max:100'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Inscrição inválida.', 'errors' => $validator->errors()], 422);
        }
        $dados = $validator->validated();

        $inscricao = WhatsAppPushInscricao::query()->updateOrCreate(
            ['endpoint_hash' => WhatsAppPushInscricao::hashDo($dados['endpoint'])],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $dados['endpoint'],
                'p256dh' => $dados['keys']['p256dh'],
                'auth' => $dados['keys']['auth'],
                'aparelho' => Str::limit((string) $request->userAgent(), 250, ''),
            ],
        );

        return response()->json(['ok' => true, 'id' => $inscricao->id]);
    }

    /** Desliga o aviso neste aparelho. Só apaga inscrição do próprio usuário. */
    public function cancelar(Request $request): JsonResponse
    {
        $endpoint = (string) $request->input('endpoint');
        $apagadas = $endpoint === '' ? 0 : WhatsAppPushInscricao::query()
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', WhatsAppPushInscricao::hashDo($endpoint))
            ->delete();

        return response()->json(['ok' => true, 'apagadas' => $apagadas]);
    }
}
