<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Checkout\Models\Order;
use App\Modules\WhatsApp\Jobs\ReplyWithManuela;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Models\WhatsAppPushInscricao;
use App\Modules\WhatsApp\Services\ConversorDeVideo;
use App\Modules\WhatsApp\Services\ConversorDeVoz;
use App\Modules\WhatsApp\Services\ManuelaAgentClient;
use App\Modules\WhatsApp\Services\WhatsAppMediaDownloader;
use App\Modules\WhatsApp\Services\WhatsAppModelos;
use App\Modules\WhatsApp\Services\WhatsAppOutbox;
use App\Modules\WhatsApp\Support\AvisoNoCelular;
use App\Modules\WhatsApp\Support\ClienteDaConversa;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * Tela "Conversas" (pedido explícito 2026-10-08): todas as conversas do
 * WhatsApp oficial num layout igual ao do WhatsApp Web, atualizando sozinha.
 *
 * "Tempo real" é polling de 3s em /atualizacoes: a hospedagem compartilhada
 * não segura websocket (Reverb/Pusher) nem SSE com processo preso. A consulta
 * é leve: só o que mudou desde o último `since`, usando updated_at.
 */
class WhatsAppInboxController extends Controller
{
    private const CONVERSATION_PAGE = 300;

    private const MESSAGE_PAGE = 80;

    private const DOCUMENT_MAX_KB = 60 * 1024;

    // Formatos que o WhatsApp mostra como foto/vídeo/áudio; o resto vai como documento.
    private const IMAGE_TYPES = ['image/jpeg', 'image/png'];

    private const VIDEO_TYPES = ['video/mp4', 'video/3gpp'];

    /** Extensões de vídeo que chegam com mime genérico e precisam virar MP4. */
    private const VIDEO_EXTENSOES = ['mov', 'qt', 'm4v', 'webm', 'mkv', 'avi', 'wmv', 'hevc'];

    private const AUDIO_TYPES = ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/amr', 'audio/ogg'];

    public function index(WhatsAppSettings $settings, ManuelaAgentClient $agent): Response
    {
        return Inertia::render('Admin/WhatsApp/Inbox', $this->inboxProps($settings, $agent));
    }

    /**
     * App de celular (PWA, pedido do Lira 29/11/2026): a mesma caixa, em tela
     * própria para o celular, com aviso de mensagem nova (Web Push). Usa os
     * mesmos endpoints da tela de Conversas.
     */
    public function app(WhatsAppSettings $settings, ManuelaAgentClient $agent): Response
    {
        return Inertia::render('Admin/WhatsApp/App', $this->inboxProps($settings, $agent) + [
            'appConfig' => request()->is('kora-zap', 'kora-zap/*') ? ['escopo' => '/kora-zap', 'api' => '/kora-zap/conversas'] : ['escopo' => '/admin/app/whatsapp', 'api' => '/admin/whatsapp/conversas'],
            'push' => [
                'chavePublica' => AvisoNoCelular::chavePublica(),
                'inscricoes' => WhatsAppPushInscricao::query()->where('user_id', request()->user()->id)->count(),
            ],
            'lojas' => collect(WhatsAppNumeros::lojas())->map(fn ($loja) => ['chave' => $loja, 'nome' => WhatsAppNumeros::nome($loja)])->values(),
        ]);
    }

    /** @return array<string, mixed> */
    private function inboxProps(WhatsAppSettings $settings, ManuelaAgentClient $agent): array
    {
        return [
            'conversations' => $this->conversationQuery()->limit(self::CONVERSATION_PAGE)->get()->map(fn ($c) => $this->conversationPayload($c)),
            'serverTime' => now()->toISOString(),
            'status' => [
                'readyToSend' => $settings->isReadyToSend(),
                'enabled' => $settings->bool('enabled'),
                'autoReply' => $settings->bool('auto_reply_enabled'),
                'manuelaRemote' => $agent->isConfigured(),
                'attendantName' => $settings->get('attendant_name'),
                'brandName' => $settings->get('brand_name'),
            ],
        ];
    }

    public function messages(Request $request, WhatsAppConversation $conversation, ClienteDaConversa $clientes): JsonResponse
    {
        $query = $conversation->messages()
            ->whereIn('direction', ['inbound', 'outbound'])
            ->where('type', '!=', 'reaction')
            ->orderByDesc('id')
            ->limit(self::MESSAGE_PAGE);

        if ($request->filled('before')) {
            $query->where('id', '<', (int) $request->query('before'));
        }

        $messages = $query->get()->reverse()->values();
        $reacoes = $this->reacoes($conversation->id);

        // Cliente e vendas só ao abrir a conversa (não a cada página de mensagens antigas).
        $extra = [];
        if (! $request->filled('before')) {
            $cliente = $clientes->identificar($conversation);
            $clientes->lembrar($conversation, $cliente);
            $extra['cliente'] = $cliente;
        }

        return response()->json([
            'conversation' => $this->conversationPayload($conversation) + $extra,
            'messages' => $messages->map(fn ($m) => $this->messagePayload($m, $reacoes, $conversation->loja)),
            'hasMore' => $messages->count() === self::MESSAGE_PAGE,
        ]);
    }

    /**
     * "Nova conversa" (botão + da lista, pedido do Lira 2026-10-23): acha o
     * cliente pelo telefone ou pelo número do pedido (ID, número da loja ou
     * do canal, com ou sem #) e diz de qual loja ele é.
     */
    public function buscarContato(Request $request, ClienteDaConversa $clientes): JsonResponse
    {
        $termo = trim(ltrim(trim((string) $request->query('q')), '#'));
        if ($termo === '' || mb_strlen($termo) > 40) {
            return response()->json(['resultados' => []]);
        }

        $resultados = collect();
        $digitos = preg_replace('/\D+/', '', $termo);

        $pedidos = Order::query()
            ->with('user')
            ->where(fn ($q) => $q
                ->where('external_order_id', $termo)
                ->when($digitos === $termo && strlen($digitos) <= 9, fn ($q) => $q->orWhere('id', (int) $digitos)))
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        foreach ($pedidos as $pedido) {
            $telefone = WhatsAppPhone::normalize($pedido->shipping_whatsapp)
                ?? WhatsAppPhone::normalize($pedido->shipping_phone)
                ?? WhatsAppPhone::normalize($pedido->user?->phone);
            $resultados->push($this->contato($telefone, $clientes->porTelefone($telefone, $pedido), $pedido));
        }

        $telefone = WhatsAppPhone::normalize($termo);
        if ($telefone && ! $resultados->contains(fn ($r) => $r['telefone'] && WhatsAppPhone::mesmoNumero($r['telefone'], [$telefone]))) {
            $cliente = $clientes->porTelefone($telefone);
            $principal = isset($cliente['pedidos'][0]) ? Order::query()->find($cliente['pedidos'][0]['id']) : null;
            $resultados->push($this->contato($telefone, $cliente, $principal));
        }

        return response()->json(['resultados' => $resultados->values()]);
    }

    /**
     * Abre a conversa escolhida na busca: a que já existe com o número (mesmo
     * sem o nono dígito) ou uma nova, no WhatsApp da loja do pedido.
     * Começa com humanos atendendo: quem iniciou é a equipe.
     */
    public function iniciar(Request $request, ClienteDaConversa $clientes): JsonResponse
    {
        $validated = $request->validate([
            'telefone' => ['required', 'string', 'max:30'],
            'pedido_id' => ['nullable', 'integer'],
        ]);

        $telefone = WhatsAppPhone::normalize($validated['telefone']);
        if (! $telefone) {
            return response()->json(['message' => 'Telefone inválido: use DDD + número, por exemplo 11 98765-4321.'], 422);
        }

        $pedido = filled($validated['pedido_id'] ?? null) ? Order::query()->with('user')->find($validated['pedido_id']) : null;
        $cliente = $clientes->porTelefone($telefone, $pedido);
        $pedido ??= isset($cliente['pedidos'][0]) ? Order::query()->find($cliente['pedidos'][0]['id']) : null;
        $loja = $pedido ? WhatsAppNumeros::lojaDoPedido($pedido) : WhatsAppNumeros::KAZAKORA;

        $conversation = WhatsAppConversation::paraNumero($telefone, $loja, [
            'phone' => $telefone,
            'profile_name' => $cliente['nome'] ?? null,
            'status' => 'open',
            'ai_enabled' => false,
            'unread_count' => 0,
            'last_message_at' => now(),
        ]);

        if ($pedido && ! isset($conversation->metadata['pedido_escolhido'])) {
            $conversation->metadata = array_merge($conversation->metadata ?? [], ['pedido_escolhido' => $pedido->id]);
            WhatsAppConversation::withoutTimestamps(fn () => $conversation->saveQuietly());
        }
        $cliente = $clientes->identificar($conversation);
        $clientes->lembrar($conversation, $cliente);

        return response()->json([
            'conversation' => $this->conversationPayload($conversation->fresh()) + ['cliente' => $cliente],
        ]);
    }

    /** @return array<string, mixed> */
    private function contato(?string $telefone, ?array $cliente, ?Order $pedido): array
    {
        $loja = $pedido ? WhatsAppNumeros::lojaDoPedido($pedido) : WhatsAppNumeros::KAZAKORA;

        return [
            'telefone' => $telefone,
            'pedidoId' => $pedido?->id,
            'cliente' => $cliente,
            // WhatsApp que vai falar com o cliente (FerraKora só com o número dela ligado).
            'numeroLoja' => $loja,
            'numeroLojaNome' => WhatsAppNumeros::nome($loja),
            'conversaId' => WhatsAppConversation::doNumero($telefone, $loja)?->id,
        ];
    }

    public function updates(Request $request): JsonResponse
    {
        $now = now();
        // 2s de folga: mensagem gravada no mesmo segundo do último poll não se perde
        // (o front deduplica por id).
        $since = $request->filled('since')
            // O front manda ISO em UTC; o banco grava no fuso do app.
            ? Carbon::parse($request->query('since'))->setTimezone(config('app.timezone'))->subSeconds(2)
            : $now->copy()->subMinute();

        $conversations = $this->conversationQuery()
            ->where('updated_at', '>=', $since)
            ->limit(self::CONVERSATION_PAGE)
            ->get();

        $messages = collect();
        if ($request->filled('conversation')) {
            $messages = WhatsAppMessage::query()
                ->where('conversation_id', (int) $request->query('conversation'))
                ->whereIn('direction', ['inbound', 'outbound'])
                ->where('type', '!=', 'reaction')
                ->where('updated_at', '>=', $since)
                ->orderBy('id')
                ->limit(200)
                ->get();
        }
        $reacoes = $request->filled('conversation') ? $this->reacoes((int) $request->query('conversation')) : [];
        $loja = $messages->isNotEmpty() ? WhatsAppConversation::query()->whereKey((int) $request->query('conversation'))->value('loja') : null;

        return response()->json([
            'serverTime' => $now->toISOString(),
            'conversations' => $conversations->map(fn ($c) => $this->conversationPayload($c)),
            'messages' => $messages->map(fn ($m) => $this->messagePayload($m, $reacoes, $loja)),
        ]);
    }

    /**
     * Avisos de mensagem nova no admin inteiro (toasts no canto superior
     * direito, ver WhatsAppToasts.vue). Sem `after`, só devolve o último id
     * pra não despejar mensagem antiga quando a pessoa abre o painel.
     */
    public function incoming(Request $request): JsonResponse
    {
        $unread = WhatsAppConversation::query()->where('unread_count', '>', 0)->count();

        if (! $request->filled('after')) {
            return response()->json([
                'lastId' => (int) WhatsAppMessage::query()->max('id'),
                'messages' => [],
                'unreadConversations' => $unread,
            ]);
        }

        $messages = WhatsAppMessage::query()
            ->with('conversation:id,profile_name,phone,wa_id')
            ->where('id', '>', (int) $request->query('after'))
            ->where('direction', 'inbound')
            ->orderBy('id')
            ->limit(10)
            ->get();

        return response()->json([
            'lastId' => max((int) $request->query('after'), (int) WhatsAppMessage::query()->max('id')),
            'unreadConversations' => $unread,
            'messages' => $messages->map(fn (WhatsAppMessage $m) => [
                'id' => $m->id,
                'conversationId' => $m->conversation_id,
                'name' => $m->conversation?->profile_name,
                'phone' => $m->conversation?->phone ?? $m->conversation?->wa_id,
                'preview' => $m->preview(),
                'at' => ($m->received_at ?? $m->created_at)?->toISOString(),
            ]),
        ]);
    }

    public function send(Request $request, WhatsAppConversation $conversation, WhatsAppOutbox $outbox): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:4096'],
        ]);

        $this->humanTakesOver($conversation);

        $message = $outbox->sendText($conversation, $validated['body'], $request->user()->name, $request->user()->id);

        return response()->json([
            'message' => $this->messagePayload($message, [], $conversation->loja),
            'conversation' => $this->conversationPayload($conversation->fresh()),
        ]);
    }

    /**
     * Reagir a uma mensagem com emoji, como no WhatsApp (pedido do Lira
     * 28/12/2026). Mesmo emoji de novo ou emoji vazio = tirar a reação.
     * Devolve a mensagem reagida já com o selo novo.
     */
    public function react(Request $request, WhatsAppConversation $conversation, WhatsAppMessage $message, WhatsAppOutbox $outbox): JsonResponse
    {
        abort_unless($message->conversation_id === $conversation->id, 404);

        $validated = $request->validate([
            'emoji' => ['present', 'nullable', 'string', 'max:32'],
        ]);
        $emoji = trim((string) ($validated['emoji'] ?? ''));

        // Emoji é texto curto sem letra/número (sem regex de Unicode: PCRE 10.39 do servidor).
        if (mb_strlen($emoji) > 10 || strpbrk($emoji, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<>&"\'') !== false) {
            return response()->json(['message' => 'Escolha um emoji.'], 422);
        }

        if ($message->type === 'reaction' || ! in_array($message->direction, ['inbound', 'outbound'], true)) {
            return response()->json(['message' => 'Não dá para reagir a esta mensagem.'], 422);
        }

        try {
            $outbox->sendReaction($conversation, $message, $emoji, $request->user()->name, $request->user()->id);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => $this->messagePayload($message->fresh(), $this->reacoes($conversation->id), $conversation->loja),
        ]);
    }

    /**
     * Nota de voz gravada na tela (`gravacao`) ou arquivo anexado (clipe).
     * Limites da Meta: imagem 5 MB, áudio e vídeo 16 MB, documento 100 MB
     * (aqui 60 MB, abaixo do client_max_body_size de 64M do nginx).
     */
    public function sendMedia(Request $request, WhatsAppConversation $conversation, WhatsAppOutbox $outbox, ConversorDeVoz $conversor, ConversorDeVideo $conversorDeVideo): JsonResponse
    {
        // Validator manual: no admin o Laravel só responde JSON em api/*; um
        // ValidationException aqui viraria redirect e a tela não veria o motivo.
        $validator = Validator::make($request->all(), [
            'arquivo' => ['required', 'file', 'max:'.self::DOCUMENT_MAX_KB],
            'gravacao' => ['sometimes', 'boolean'],
            'legenda' => ['nullable', 'string', 'max:1024'],
        ], [
            'arquivo.required' => 'Escolha um arquivo.',
            'arquivo.max' => 'Arquivo grande demais: o limite é 60 MB.',
            'arquivo.uploaded' => 'O arquivo não chegou ao servidor (grande demais?).',
            'legenda.max' => 'Legenda grande demais: até 1024 caracteres.',
        ]);
        if ($validator->fails()) {
            return $this->mediaError($validator->errors()->first());
        }
        $validated = $validator->validated();

        $file = $request->file('arquivo');
        $caption = filled($validated['legenda'] ?? null) ? trim($validated['legenda']) : null;
        $temporary = null;

        // Gravar áudio é coisa do atendente humano: com a Manuela atendendo,
        // a tela deixa o microfone desligado e o servidor recusa também.
        if ($request->boolean('gravacao') && $conversation->ai_enabled) {
            return $this->mediaError('Áudio gravado só no modo humano: desligue a chave da Manuela para gravar.');
        }

        if ($request->boolean('gravacao')) {
            try {
                $temporary = $conversor->paraOgg($file->getRealPath());
            } catch (Throwable $exception) {
                Log::warning('whatsapp_voice_convert_failed', ['conversation_id' => $conversation->id, 'error' => $exception->getMessage()]);

                return $this->mediaError('Não deu para converter o áudio gravado. Tente de novo.');
            }
            [$type, $path, $mime, $name, $caption] = ['audio', $temporary, 'audio/ogg', 'audio.ogg', null];
        } else {
            $mime = $file->getMimeType() ?: 'application/octet-stream';
            $size = $file->getSize();
            $path = $file->getRealPath();
            $name = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), -200) ?: 'arquivo';
            $extensao = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            // Vídeo em formato que a Meta recusa (.mov do iPhone etc.) vira MP4
            // antes de subir (caso real 07/12/2026).
            $ehVideo = str_starts_with($mime, 'video/') || in_array($extensao, self::VIDEO_EXTENSOES, true);
            if ($ehVideo && ! in_array($mime, self::VIDEO_TYPES, true)) {
                try {
                    $temporary = $conversorDeVideo->paraMp4($path);
                } catch (Throwable $exception) {
                    Log::warning('whatsapp_video_convert_failed', ['conversation_id' => $conversation->id, 'error' => $exception->getMessage()]);

                    return $this->mediaError('Não deu para converter o vídeo para MP4. Tente de novo ou mande em MP4.');
                }
                [$path, $mime, $size] = [$temporary, 'video/mp4', filesize($temporary)];
                $name = (pathinfo($name, PATHINFO_FILENAME) ?: 'video').'.mp4';
            }

            $type = match (true) {
                in_array($mime, self::IMAGE_TYPES, true) && $size <= 5 * 1024 * 1024 => 'image',
                in_array($mime, self::VIDEO_TYPES, true) && $size <= 16 * 1024 * 1024 => 'video',
                in_array($mime, self::AUDIO_TYPES, true) && $size <= 16 * 1024 * 1024 && ! $caption => 'audio',
                default => 'document',
            };
        }

        if ($type === 'audio' && filesize($path) > 16 * 1024 * 1024) {
            if ($temporary) {
                @unlink($temporary);
            }

            return $this->mediaError('Áudio grande demais: o WhatsApp aceita até 16 MB.');
        }

        $this->humanTakesOver($conversation);

        try {
            $message = $outbox->sendMedia($conversation, $type, $path, $mime, $request->user()->name, $request->user()->id, $caption, $name, $request->boolean('gravacao'));
        } finally {
            if ($temporary) {
                @unlink($temporary);
            }
        }

        return response()->json([
            'message' => $this->messagePayload($message, [], $conversation->loja),
            'conversation' => $this->conversationPayload($conversation->fresh()),
        ]);
    }

    private function mediaError(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['arquivo' => [$message]]], 422);
    }

    /** Pessoa respondeu: a Manuela sai da conversa até alguém devolver, e o alerta de "precisa de humano" está atendido. */
    /**
     * Modelos aprovados do número da conversa (pedido do Lira 11/11/2026),
     * para mandar fora da janela de 24h sem ir para Disparos.
     */
    public function modelos(Request $request, WhatsAppConversation $conversation, WhatsAppModelos $modelos): JsonResponse
    {
        if ($request->boolean('atualizar')) {
            $modelos->esquecer($conversation->loja);
        }

        try {
            $lista = $modelos->aprovados($conversation->loja);
        } catch (Throwable $exception) {
            Log::warning('whatsapp_modelos_falhou', ['loja' => $conversation->loja, 'error' => $exception->getMessage()]);

            return response()->json(['message' => $exception->getMessage()], 502);
        }

        return response()->json(['loja' => WhatsAppNumeros::nome($conversation->loja), 'modelos' => $lista]);
    }

    public function sendTemplate(Request $request, WhatsAppConversation $conversation, WhatsAppModelos $modelos, WhatsAppOutbox $outbox): JsonResponse
    {
        $validated = $request->validate([
            'nome' => ['required', 'string', 'max:512'],
            'idioma' => ['required', 'string', 'max:16'],
            'variaveis' => ['nullable', 'array'],
            'variaveis.*' => ['nullable', 'string', 'max:1024'],
            'botoes' => ['nullable', 'array'],
            'botoes.*' => ['nullable', 'string', 'max:2000'],
            'cabecalho_link' => ['nullable', 'url:https', 'max:2000'],
        ]);

        try {
            $modelo = $modelos->encontrar($conversation->loja, $validated['nome'], $validated['idioma']);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        if ($modelo === null) {
            return response()->json(['message' => 'Esse modelo não está aprovado no WhatsApp da '.WhatsAppNumeros::nome($conversation->loja).'.'], 422);
        }

        if (! $modelo['suportado']) {
            return response()->json(['message' => $modelo['motivo']], 422);
        }

        $valores = [];
        foreach ($modelo['variaveis'] as $chave) {
            $valor = trim((string) ($validated['variaveis'][$chave] ?? ''));
            if ($valor === '') {
                return response()->json(['message' => "Preencha a variável {{{$chave}}} do modelo."], 422);
            }
            $valores[$chave] = $valor;
        }

        $botoes = [];
        foreach ($modelo['botoes'] as $botao) {
            if (! $botao['variavel']) {
                continue;
            }
            $valor = trim((string) ($validated['botoes'][$botao['indice']] ?? ''));
            if ($valor === '') {
                return response()->json(['message' => "Preencha o final do link do botão \"{$botao['texto']}\"."], 422);
            }
            $botoes[$botao['indice']] = $valor;
        }

        $formato = $modelo['cabecalho']['formato'] ?? null;
        if (in_array($formato, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && blank($validated['cabecalho_link'] ?? null)) {
            return response()->json(['message' => 'Esse modelo tem '.['IMAGE' => 'imagem', 'VIDEO' => 'vídeo', 'DOCUMENT' => 'documento'][$formato].' no cabeçalho: cole o link (https) do arquivo.'], 422);
        }

        $this->humanTakesOver($conversation);

        $message = $outbox->sendTemplate($conversation, $modelo, $valores, $botoes, $validated['cabecalho_link'] ?? null, $request->user()->name, $request->user()->id);

        return response()->json([
            'message' => $this->messagePayload($message, [], $conversation->loja),
            'conversation' => $this->conversationPayload($conversation->fresh()),
        ]);
    }

    private function humanTakesOver(WhatsAppConversation $conversation): void
    {
        $conversation->update([
            'ai_enabled' => false,
            'unread_count' => 0,
            'needs_human' => false,
            'status' => $conversation->status === 'needs_human' ? 'open' : $conversation->status,
        ]);
    }

    public function markRead(WhatsAppConversation $conversation): JsonResponse
    {
        if ($conversation->unread_count > 0) {
            $conversation->update(['unread_count' => 0]);
        }

        return response()->json(['conversation' => $this->conversationPayload($conversation)]);
    }

    public function toggleManuela(Request $request, WhatsAppConversation $conversation): JsonResponse
    {
        $validated = $request->validate(['ai_enabled' => ['required', 'boolean']]);

        $wasEnabled = (bool) $conversation->ai_enabled;

        // Mexer na chave resolve o alerta de "precisa de humano" nos dois
        // sentidos: humano assumiu (pedido 2026-10-08: "após ticar a flag com
        // humano, remover a badge vermelha") ou devolveu pra Manuela.
        $conversation->update([
            'ai_enabled' => $validated['ai_enabled'],
            'needs_human' => false,
            'status' => $conversation->status === 'needs_human' ? 'open' : $conversation->status,
        ]);

        // Ligou a chave com o cliente esperando resposta: a Manuela responde
        // a última mensagem dele na hora (dentro da janela de 24h da Meta).
        if (! $wasEnabled && $conversation->ai_enabled && $conversation->insideServiceWindow()) {
            $last = $conversation->messages()->whereIn('direction', ['inbound', 'outbound'])->orderByDesc('id')->first();

            if ($last?->direction === 'inbound') {
                ReplyWithManuela::dispatch($conversation->id, $last->id)->afterResponse();
            }
        }

        return response()->json(['conversation' => $this->conversationPayload($conversation->fresh())]);
    }

    /** Apaga a conversa e todas as mensagens dela (só deste lado: o cliente continua com o histórico no celular). */
    public function destroy(WhatsAppConversation $conversation): JsonResponse
    {
        DB::transaction(function () use ($conversation) {
            $conversation->messages()->delete();
            $conversation->delete();
        });
        Storage::disk('local')->deleteDirectory('whatsapp/enviadas/'.$conversation->id);

        return response()->json(['deleted' => $conversation->id]);
    }

    public function updateStatus(Request $request, WhatsAppConversation $conversation): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', 'in:open,resolved']]);

        $conversation->update([
            'status' => $validated['status'],
            'needs_human' => $validated['status'] === 'resolved' ? false : $conversation->needs_human,
            'unread_count' => 0,
        ]);

        return response()->json(['conversation' => $this->conversationPayload($conversation->fresh())]);
    }

    /**
     * Mídia recebida (foto, áudio, vídeo, documento) só existe na Meta: o ID
     * vira uma URL temporária que exige o token. Proxy aqui pra tela mostrar
     * sem expor o token pro navegador.
     */
    public function media(WhatsAppMessage $message, WhatsAppMediaDownloader $downloader): HttpResponse
    {
        $headers = ['Cache-Control' => 'private, max-age=86400'];
        $fileName = $message->payload['document']['filename'] ?? null;
        if ($fileName) {
            $headers['Content-Disposition'] = HeaderUtils::makeDisposition('inline', $fileName, Str::ascii($fileName) ?: 'documento');
        }

        // Enviado pela tela: cópia local, sem ir à Meta.
        $local = $message->localMediaPath();
        if ($local && Storage::disk('local')->exists($local)) {
            return Storage::disk('local')->response($local, null, $headers + [
                'Content-Type' => $message->payload[$message->type]['mime_type'] ?? Storage::disk('local')->mimeType($local),
            ]);
        }

        $file = $downloader->download($message);
        abort_unless($file, 404);

        return response($file['body'], 200, $headers + ['Content-Type' => $file['mime_type']]);
    }

    private function conversationQuery()
    {
        return WhatsAppConversation::query()
            ->select('whatsapp_conversations.*')
            // Status (✓, ✓✓, azul) da última mensagem, para o tique da prévia na lista.
            ->addSelect(['ultimo_status' => $this->ultimoStatusQuery()->whereColumn('conversation_id', 'whatsapp_conversations.id')])
            ->whereNotNull('last_message_preview')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');
    }

    /** Última mensagem que aparece na conversa (a mesma da prévia da lista). */
    private function ultimoStatusQuery()
    {
        return WhatsAppMessage::query()
            ->select('status')
            ->whereIn('direction', ['inbound', 'outbound'])
            ->where('type', '!=', 'reaction')
            ->orderByDesc('id')
            ->limit(1);
    }

    /** Tique da prévia na lista: só quando a última mensagem foi nossa. */
    private function previewStatus(WhatsAppConversation $c): ?string
    {
        if ($c->last_message_direction !== 'outbound') {
            return null;
        }

        return array_key_exists('ultimo_status', $c->getAttributes())
            ? $c->getAttribute('ultimo_status')
            : $this->ultimoStatusQuery()->where('conversation_id', $c->id)->value('status');
    }

    private function conversationPayload(WhatsAppConversation $c): array
    {
        return [
            'id' => $c->id,
            'waId' => $c->wa_id,
            // Número que atende a conversa (KazaKora ou FerraKora).
            'loja' => $c->loja ?? WhatsAppNumeros::KAZAKORA,
            'lojaNome' => WhatsAppNumeros::nome($c->loja),
            'name' => $c->profile_name,
            'phone' => $c->phone ?? $c->wa_id,
            'status' => $c->status,
            'needsHuman' => (bool) $c->needs_human,
            'aiEnabled' => (bool) $c->ai_enabled,
            'unread' => (int) $c->unread_count,
            'preview' => $c->last_message_preview,
            'previewDirection' => $c->last_message_direction,
            'previewStatus' => $this->previewStatus($c),
            'lastMessageAt' => $c->last_message_at?->toISOString(),
            'insideWindow' => $c->insideServiceWindow(),
            // Venda e nome do cadastro guardados ao abrir a conversa (ClienteDaConversa).
            'pedidoId' => $c->metadata['pedido_id'] ?? null,
            'clienteNome' => $c->metadata['cliente_nome'] ?? null,
            // Loja do cliente (kazakora.com ou ferrakora.devlira.com.br), pela venda principal.
            'clienteLoja' => isset($c->metadata['cliente_loja']) ? ClienteDaConversa::loja($c->metadata['cliente_loja']) : null,
        ];
    }

    /**
     * Reações por wa_message_id da mensagem reagida: a do cliente (inbound) e
     * a nossa (outbound). Vale a última de cada lado; emoji vazio = removida.
     * A nossa que a Meta recusou não conta.
     *
     * @return array<string, array<string, string>>
     */
    private function reacoes(int $conversationId): array
    {
        $porAlvo = [];
        WhatsAppMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('type', 'reaction')
            ->whereNotIn('status', ['failed', 'pending', 'draft_no_token'])
            ->orderBy('id')
            ->get(['direction', 'payload'])
            ->each(function (WhatsAppMessage $r) use (&$porAlvo) {
                $alvo = $r->payload['reaction']['message_id'] ?? null;
                if ($alvo) {
                    $porAlvo[$alvo][$r->direction] = (string) ($r->payload['reaction']['emoji'] ?? '');
                }
            });

        return $porAlvo;
    }

    /**
     * Balão do modelo igual ao do WhatsApp (pedido do Lira 23/11/2026):
     * imagem do cabeçalho, corpo com variáveis e formatação, rodapé e botões.
     * Mensagem antiga, sem as variáveis no payload, ou modelo que não está
     * mais aprovado: null, e a tela mostra o texto gravado.
     *
     * @return array<string, mixed>|null
     */
    private function templateRender(WhatsAppMessage $m, ?string $loja): ?array
    {
        $payload = $m->payload ?? [];
        if ($m->type !== 'template' || ! filled($payload['template'] ?? null) || ! array_key_exists('variaveis', $payload)) {
            return null;
        }

        $modelos = $this->modelosDaLoja($loja ?? $m->conversation?->loja ?? WhatsAppNumeros::KAZAKORA);
        foreach ($modelos as $modelo) {
            if ($modelo['nome'] === $payload['template'] && $modelo['idioma'] === ($payload['idioma'] ?? $modelo['idioma'])) {
                return WhatsAppModelos::renderizar($modelo, $payload);
            }
        }

        return null;
    }

    /** @var array<string, list<array<string, mixed>>> */
    private array $modelosPorLoja = [];

    /**
     * Modelos aprovados da loja, uma vez por requisição. A Graph fora do ar
     * não pode travar o polling de 3s: a falha fica guardada 2 minutos e os
     * balões caem no texto gravado.
     *
     * @return list<array<string, mixed>>
     */
    private function modelosDaLoja(string $loja): array
    {
        $loja = WhatsAppNumeros::normalizar($loja);
        if (array_key_exists($loja, $this->modelosPorLoja)) {
            return $this->modelosPorLoja[$loja];
        }

        $falhou = "whatsapp_modelos_falhou_{$loja}";
        if (Cache::has($falhou)) {
            return $this->modelosPorLoja[$loja] = [];
        }

        try {
            return $this->modelosPorLoja[$loja] = app(WhatsAppModelos::class)->aprovados($loja);
        } catch (Throwable $exception) {
            Log::info('whatsapp_modelos_balao_indisponivel', ['loja' => $loja, 'error' => mb_substr($exception->getMessage(), 0, 200)]);
            Cache::put($falhou, true, now()->addMinutes(2));

            return $this->modelosPorLoja[$loja] = [];
        }
    }

    /** @param  array<string, array<string, string>>  $reacoes */
    private function messagePayload(WhatsAppMessage $m, array $reacoes = [], ?string $loja = null): array
    {
        $payload = $m->payload ?? [];

        return [
            'template_render' => $this->templateRender($m, $loja),
            'id' => $m->id,
            'direction' => $m->direction,
            'type' => $m->type,
            'body' => $m->body,
            'status' => $m->status,
            'sentBy' => $m->sent_by,
            'at' => ($m->received_at ?? $m->sent_at ?? $m->created_at)?->toISOString(),
            'hasMedia' => $m->hasMedia(),
            'mimeType' => $payload[$m->type]['mime_type'] ?? null,
            'fileName' => $payload['document']['filename'] ?? null,
            'transcription' => $payload['transcription'] ?? null,
            'error' => $m->status === 'failed' ? ($payload['error'] ?? null) : null,
            // Selo embaixo do balão: a do cliente primeiro, depois a nossa.
            'reactions' => array_values(array_filter([
                $reacoes[$m->wa_message_id]['inbound'] ?? '',
                $reacoes[$m->wa_message_id]['outbound'] ?? '',
            ], 'filled')),
            'customerReaction' => ($reacoes[$m->wa_message_id]['inbound'] ?? '') ?: null,
            'myReaction' => ($reacoes[$m->wa_message_id]['outbound'] ?? '') ?: null,
            'canReact' => filled($m->wa_message_id) && $m->status !== 'failed',
        ];
    }
}
