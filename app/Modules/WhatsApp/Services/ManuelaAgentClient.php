<?php

namespace App\Modules\WhatsApp\Services;

use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Modules\WhatsApp\Support\ManuelaSemPreco;
use App\Modules\WhatsApp\Support\SuporteSemPedido;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * O cérebro da Manuela. Dois caminhos, nesta ordem:
 *
 * 1. Hermes (MANUELA_AGENT_URL): API server compatível com OpenAI
 *    (POST /v1/chat/completions, Bearer = API_SERVER_KEY).
 * 2. Gemini da conta do dono (GEMINI_API_KEY) — o que está valendo desde
 *    2026-10-08 ("vamos deixar ela respondendo tudo").
 *
 * Os dois são sem estado: cada chamada leva o histórico da conversa.
 *
 * Contrato da resposta: só o texto que vai pro cliente. Se precisar de uma
 * pessoa, a Manuela começa com [HUMANO] — a conversa é sinalizada na tela.
 */
class ManuelaAgentClient
{
    public const HANDOFF_TAG = '[HUMANO]';

    /**
     * Resposta negativa ("não sei", "não tem"): a Manuela começa com esta
     * marcação e a resposta NÃO vai ao cliente; o time de Atendimento é
     * alertado para assumir (pedido do Lira 2026-10-25).
     */
    public const ALERT_TAG = '[ALERTA_ATENDIMENTO]';

    /**
     * Cliente insistiu no preço, pediu desconto ou cupom: o cliente recebe
     * ManuelaSemPreco::RESPOSTA e uma pessoa assume (pedido do Lira 2026-10-31).
     */
    public const GERENCIA_TAG = '[GERENCIA]';

    /** Rede de segurança: negativas óbvias sem a marcação (comparado sem acento, minúsculas). */
    private const NEGATIVAS = '/\bnao sei\b|\bnao tenho (essa |a )?(informacao|certeza)|\bnao tenho como (confirmar|informar|afirmar)|\bnao consigo (confirmar|informar|afirmar)|\bnao (encontrei|localizei|achei)\b|\bnao temos\b|\bnao tem (esse|essa|este|esta|disponivel|a informacao)|\bnao trabalhamos com\b|\bnao possuimos\b|\bnao consta\b/';

    /** Mensagem enquanto procura na Shopee/ML (pedido 2026-10-08, texto do Lira). */
    public const SEARCHING_ELSEWHERE_REPLY = 'Só mais um minutinho que estou verificando em outro catálogo 😊';

    /** Produto que a Manuela abriu com o cliente: fica na conversa pras próximas dúvidas. */
    public const PRODUCT_CONTEXT_KEY = 'manuela_produto';

    /** Conversa longa com o time (30/11/2026): 20 cortava o que o José tinha combinado. */
    private const HISTORY_LIMIT = 40;

    /** Voltas de ferramenta por resposta (buscar, abrir): evita laço infinito. */
    private const MAX_TOOL_ROUNDS = 4;

    public function __construct(private readonly GeminiClient $gemini, private readonly ManuelaProductSearch $products) {}

    public function isConfigured(): bool
    {
        return $this->provider() !== null;
    }

    /** 'hermes', 'gemini' ou null (cai nas regras locais). */
    public function provider(): ?string
    {
        return match (true) {
            filled(config('services.whatsapp.manuela_url')) => 'hermes',
            $this->gemini->isConfigured() => 'gemini',
            default => null,
        };
    }

    /**
     * @param  (callable(string): void)|null  $sendNow  manda uma mensagem pro cliente na hora (o "só um minutinho")
     * @return array{reply: string, needs_human: bool, provider: string, alerta_atendimento: bool, rascunho: string, gerencia?: bool, sem_pedido?: bool}
     */
    public function reply(WhatsAppConversation $conversation, string $systemPrompt, ?callable $sendNow = null): array
    {
        $provider = $this->provider() ?? throw new RuntimeException('Manuela sem cérebro configurado (nem Hermes nem Gemini).');

        $text = $provider === 'hermes'
            ? $this->replyFromHermes($conversation, $systemPrompt)
            : $this->replyFromGemini($conversation, $systemPrompt, $sendNow);

        $alerta = Str::contains($text, self::ALERT_TAG);
        $needsHuman = Str::contains($text, self::HANDOFF_TAG);
        $gerencia = Str::contains($text, self::GERENCIA_TAG);
        $semPedido = Str::contains($text, SuporteSemPedido::TAG);
        $text = self::semRotulo(trim(str_replace([self::HANDOFF_TAG, self::ALERT_TAG, self::GERENCIA_TAG, SuporteSemPedido::TAG], '', self::semRotulo($text))));

        if ($gerencia || ManuelaSemPreco::temPreco($text)) {
            return ['reply' => ManuelaSemPreco::RESPOSTA, 'needs_human' => true, 'provider' => $provider, 'alerta_atendimento' => false, 'rascunho' => $text, 'gerencia' => true];
        }

        // "Não encontrei o seu pedido" é a resposta certa aqui, não alerta
        // (suporte de quem não comprou com a gente, 01/01/2027).
        if ($semPedido && ! $alerta && $text !== '') {
            SuporteSemPedido::marcarSemPedido($conversation);

            return ['reply' => $text, 'needs_human' => $needsHuman, 'provider' => $provider, 'alerta_atendimento' => false, 'rascunho' => '', 'sem_pedido' => true];
        }

        $alerta = $alerta || self::respostaNegativa($text);

        if ($alerta) {
            return ['reply' => '', 'needs_human' => true, 'provider' => $provider, 'alerta_atendimento' => true, 'rascunho' => $text];
        }

        if ($text === '') {
            throw new RuntimeException("Manuela ({$provider}) devolveu só a marcação, sem texto pro cliente.");
        }

        return ['reply' => $text, 'needs_human' => $needsHuman, 'provider' => $provider, 'alerta_atendimento' => false, 'rascunho' => ''];
    }

    public static function respostaNegativa(string $text): bool
    {
        return (bool) preg_match(self::NEGATIVAS, Str::lower(Str::ascii($text)));
    }

    private function replyFromGemini(WhatsAppConversation $conversation, string $systemPrompt, ?callable $sendNow): string
    {
        // O Gemini quer user/model alternados e começando por user.
        $contents = [];

        foreach ($this->history($conversation) as $message) {
            $role = $message['role'] === 'user' ? 'user' : 'model';

            if ($contents === [] && $role === 'model') {
                continue;
            }

            if ($contents !== [] && end($contents)['role'] === $role) {
                $contents[array_key_last($contents)]['parts'][0]['text'] .= "\n".$message['content'];

                continue;
            }

            $contents[] = ['role' => $role, 'parts' => [['text' => $message['content']]]];
        }

        // E não aceita terminar com a fala dela (achado ao vivo: HTTP 400
        // "Requests ending with a model turn are not supported").
        while ($contents !== [] && end($contents)['role'] === 'model') {
            array_pop($contents);
        }

        if ($contents === []) {
            throw new RuntimeException('Conversa sem mensagem do cliente pra responder.');
        }

        // O "só um minutinho" sai uma vez só, mesmo que ela busque de novo.
        $sendOnce = $sendNow ? function (string $text) use (&$sendOnce, $sendNow) {
            $sendNow($text);
            $sendOnce = null;
        } : null;

        // A Manuela pede a busca (buscar_produto/abrir_produto), o sistema
        // procura de verdade e devolve; ela só fala de produto com base nisso.
        // A busca é no catálogo da KazaKora: conversa da FerraKora fica sem
        // ferramenta (produto pelo site dela ou com uma pessoa do time).
        $tools = $conversation->loja === WhatsAppNumeros::FERRAKORA ? [] : self::tools();

        for ($round = 0; $round <= self::MAX_TOOL_ROUNDS; $round++) {
            $parts = $this->gemini->request((string) config('services.gemini.chat_model'), $contents, $systemPrompt, $round < self::MAX_TOOL_ROUNDS ? $tools : []);
            $calls = collect($parts)->pluck('functionCall')->filter()->values();

            if ($calls->isEmpty()) {
                $text = GeminiClient::text($parts);

                if ($text === '') {
                    throw new RuntimeException('Gemini devolveu resposta vazia.');
                }

                return $text;
            }

            // Ferramenta chamada sem argumento volta do JSON como [] e o Gemini
            // recusa a lista (HTTP 400, achado em 01/01/2027): devolve {}.
            $contents[] = ['role' => 'model', 'parts' => array_map(function (array $parte) {
                if (isset($parte['functionCall']) && empty($parte['functionCall']['args'])) {
                    $parte['functionCall']['args'] = (object) [];
                }

                return $parte;
            }, $parts)];
            $contents[] = ['role' => 'user', 'parts' => $calls->map(fn (array $call) => ['functionResponse' => array_filter([
                'id' => $call['id'] ?? null,
                'name' => $call['name'],
                'response' => $this->runTool($conversation, $call['name'], (array) ($call['args'] ?? []), $sendOnce),
            ], fn ($value) => $value !== null)])->all()];
        }

        throw new RuntimeException('Manuela não fechou a resposta depois das buscas.');
    }

    /** @return array<int, array<string, mixed>> */
    public static function tools(): array
    {
        return [
            [
                'name' => 'buscar_produto',
                'description' => 'Procura um produto da loja pelo nome. Use sempre que o cliente falar de um produto que viu, ouviu, quer ou perguntou. Procura primeiro no site da KazaKora e, se não achar, nos anúncios da loja na Shopee e no Mercado Livre.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'termo' => ['type' => 'string', 'description' => 'Só as palavras que descrevem o produto, ex: "webcam", "caixa de ferramentas 168 peças". Sem "vi no Instagram", sem saudação.'],
                    ],
                    'required' => ['termo'],
                ],
            ],
            [
                'name' => 'abrir_produto',
                'description' => 'Abre a ficha completa (descrição, estoque, link) de um produto achado pelo buscar_produto. Se o cliente já disse qual é o produto e a busca achou ele, abra direto, sem perguntar "é esse?".',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'origem' => ['type' => 'string', 'enum' => [ManuelaProductSearch::ORIGIN_STORE, ManuelaProductSearch::ORIGIN_SHOPEE, ManuelaProductSearch::ORIGIN_MERCADO_LIVRE]],
                        'id' => ['type' => 'string'],
                    ],
                    'required' => ['origem', 'id'],
                ],
            ],
            [
                'name' => 'sugerir_presente',
                'description' => 'Lista os presentes do site da KazaKora indicados para a idade de quem vai ganhar, já na ordem de indicação (o primeiro é o mais indicado). Use SEMPRE que o cliente pedir presente/sugestão para uma criança ou adolescente, ou quando o produto da conversa não servir para a idade dele.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'idade' => ['type' => 'integer', 'description' => 'Idade de quem vai ganhar o presente, em anos.'],
                    ],
                    'required' => ['idade'],
                ],
            ],
            [
                'name' => 'consultar_prazo',
                'description' => 'Consulta o prazo de entrega pelo CEP do cliente para o produto do site aberto na conversa (o mesmo da página do produto). Use quando o cliente perguntar quando chega, prazo ou frete e já tiver passado o CEP.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'cep' => ['type' => 'string', 'description' => 'CEP com 8 números, ex: "13020390".'],
                        'quantidade' => ['type' => 'integer', 'description' => 'Quantas unidades o cliente quer (1 se ele não disse).'],
                    ],
                    'required' => ['cep'],
                ],
            ],
            [
                'name' => 'consultar_pedido',
                'description' => 'Procura a compra de quem pede suporte de um produto que já tem. Sem código nem e-mail, procura pelo telefone da conversa. Use antes de dar qualquer suporte e toda vez que a pessoa mandar um código de pedido ou e-mail.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'codigo' => ['type' => 'string', 'description' => 'Código do pedido como a pessoa escreveu, ex: "2000020539541742", "270102FT4P7GMM", "702-3634529-0391433". Nunca invente.'],
                        'email' => ['type' => 'string', 'description' => 'E-mail da compra, se a pessoa passou.'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function runTool(WhatsAppConversation $conversation, string $name, array $args, ?callable $sendNow): array
    {
        if ($name === 'abrir_produto') {
            $product = $this->products->details((string) ($args['origem'] ?? ''), (string) ($args['id'] ?? ''));

            if (! $product) {
                return ['erro' => 'Produto não encontrado. Busque de novo com buscar_produto.'];
            }

            $conversation->update(['metadata' => array_merge($conversation->metadata ?? [], [
                self::PRODUCT_CONTEXT_KEY => $product + ['aberto_em' => now()->toIso8601String()],
            ])]);

            return ['produto' => $product];
        }

        if ($name === 'consultar_prazo') {
            $produto = self::productInContext($conversation);
            $produtoId = ($produto['origem'] ?? null) === ManuelaProductSearch::ORIGIN_STORE ? (int) ($produto['id'] ?? 0) : null;

            try {
                return app(ManuelaPrazo::class)->consultar((string) ($args['cep'] ?? ''), $produtoId, (int) ($args['quantidade'] ?? 1));
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('manuela.prazo_falhou', ['conversation_id' => $conversation->id, 'error' => $exception->getMessage()]);

                return ['erro' => 'Não deu para consultar o prazo agora. Não chute: escreva só '.self::ALERT_TAG.' com o CEP e o produto.'];
            }
        }

        if ($name === 'consultar_pedido') {
            return app(SuporteSemPedido::class)->consultar($conversation, $args['codigo'] ?? null, $args['email'] ?? null);
        }

        if ($name === 'sugerir_presente') {
            return $this->presentesPorIdade((int) ($args['idade'] ?? 0));
        }

        if ($name !== 'buscar_produto') {
            return ['erro' => "Ferramenta {$name} não existe."];
        }

        $term = trim((string) ($args['termo'] ?? ''));
        $found = $this->products->searchStore($term);

        if ($found !== []) {
            return ['onde' => 'site da KazaKora', 'encontrados' => $found];
        }

        // Não está no site: avisa o cliente e procura na Shopee e no ML.
        if ($sendNow) {
            $sendNow(self::SEARCHING_ELSEWHERE_REPLY);
        }

        $found = $this->products->searchMarketplaces($term);

        return $found !== []
            ? ['onde' => 'anúncios da KazaKora na Shopee/Mercado Livre', 'aviso_ja_enviado_ao_cliente' => self::SEARCHING_ELSEWHERE_REPLY, 'encontrados' => $found]
            : ['onde' => 'nenhum catálogo', 'aviso_ja_enviado_ao_cliente' => self::SEARCHING_ELSEWHERE_REPLY, 'encontrados' => []];
    }

    /**
     * Presentes do site para a idade (config/manuela_presentes.php), na ordem
     * de indicação, só os ativos e com estoque. Sem lista para a idade: manda
     * buscar no catálogo, nunca parar no "não serve".
     *
     * @return array<string, mixed>
     */
    private function presentesPorIdade(int $idade): array
    {
        $faixa = collect(config('manuela_presentes.faixas', []))
            ->first(fn (array $f) => $idade >= (int) $f['de'] && $idade <= (int) $f['ate']);

        $presentes = collect($faixa['produtos'] ?? [])
            ->map(fn ($id) => $this->products->details(ManuelaProductSearch::ORIGIN_STORE, (string) $id))
            ->filter(fn ($p) => $p && ($p['em_estoque'] ?? false))
            ->map(fn (array $p) => ['id' => $p['id'], 'nome' => $p['nome'], 'link' => $p['link'], 'descricao' => mb_substr((string) ($p['descricao'] ?? ''), 0, 400)])
            ->values()
            ->all();

        return $presentes !== []
            ? ['onde' => 'site da KazaKora', 'idade' => $idade, 'presentes_na_ordem_de_indicacao' => $presentes]
            : ['onde' => 'site da KazaKora', 'idade' => $idade, 'presentes_na_ordem_de_indicacao' => [], 'proximo_passo' => 'Use buscar_produto com o tipo de presente (ex.: "brinquedo", "jogo") e ofereça o que achar no site.'];
    }

    /**
     * Produto aberto na conversa nas últimas 24h, pro prompt: as dúvidas
     * seguintes são respondidas com a ficha dele.
     *
     * @return array<string, mixed>|null
     */
    /**
     * Cliente que veio do botão de WhatsApp da página do produto chega com
     * "Estou vendo o produto \"X\" no site da KazaKora". O produto já fica
     * aberto na conversa, para a Manuela não perguntar "É o X?" (pedido do
     * Lira em 07/12/2026, conversas da Erika e da Eloisa).
     */
    public static function abrirProdutoDaMensagemDoSite(WhatsAppConversation $conversation): void
    {
        if (! $conversation->exists || self::productInContext($conversation)) {
            return;
        }

        $mensagens = $conversation->messages()
            ->where('direction', 'inbound')
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->limit(10)
            ->pluck('body');

        foreach ($mensagens as $texto) {
            if (! preg_match('/produto\s+["“]([^"”]{3,250})["”]/u', (string) $texto, $m)) {
                continue;
            }

            $id = \App\Modules\Catalog\Models\Product::query()->naKazaKora()->where('name', trim($m[1]))
                ->orderByRaw('parent_product_id is not null')->value('id');
            $produto = $id ? app(ManuelaProductSearch::class)->details(ManuelaProductSearch::ORIGIN_STORE, (string) $id) : null;

            if ($produto) {
                $conversation->update(['metadata' => array_merge($conversation->metadata ?? [], [
                    self::PRODUCT_CONTEXT_KEY => $produto + ['aberto_em' => now()->toIso8601String()],
                ])]);
            }

            return;
        }
    }

    public static function productInContext(WhatsAppConversation $conversation): ?array
    {
        $product = $conversation->metadata[self::PRODUCT_CONTEXT_KEY] ?? null;

        if (! is_array($product) || ! isset($product['aberto_em']) || now()->subDay()->gt($product['aberto_em'])) {
            return null;
        }

        return collect($product)->except(['aberto_em', 'preco'])->all();
    }

    private function replyFromHermes(WhatsAppConversation $conversation, string $systemPrompt): string
    {
        $response = Http::withToken((string) config('services.whatsapp.manuela_token'))
            ->acceptJson()
            ->timeout(max(10, (int) config('services.whatsapp.manuela_timeout', 60)))
            ->post($this->endpoint(), [
                'model' => config('services.whatsapp.manuela_model', 'hermes-agent'),
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ...$this->history($conversation),
                ],
                // Identifica o cliente pro Hermes separar memória/sessão por contato.
                'user' => 'whatsapp:'.($conversation->loja === WhatsAppNumeros::KAZAKORA ? '' : $conversation->loja.':').$conversation->wa_id,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Manuela (Hermes) respondeu HTTP '.$response->status().': '.Str::limit($response->body(), 300));
        }

        $text = trim((string) $response->json('choices.0.message.content'));

        if ($text === '') {
            throw new RuntimeException('Manuela (Hermes) devolveu resposta vazia.');
        }

        return $text;
    }

    /** @return array<int, array{role: string, content: string}> */
    private function history(WhatsAppConversation $conversation): array
    {
        return $conversation->messages()
            ->whereIn('direction', ['inbound', 'outbound'])
            ->whereNotIn('status', ['failed', 'draft_no_token'])
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->reverse()
            ->map(fn (WhatsAppMessage $message) => [
                'role' => $message->direction === 'inbound' ? 'user' : 'assistant',
                'content' => self::rotulo($message).$this->content($message),
            ])
            ->values()
            ->all();
    }

    /**
     * Data/hora e quem escreveu (30/11/2026: a Manuela se reapresentava no
     * dia seguinte e não sabia o que o José tinha combinado com a cliente,
     * porque tudo que a loja mandou chegava como se fosse fala dela).
     */
    public static function rotulo(WhatsAppMessage $message): string
    {
        $quando = $message->created_at?->copy()->setTimezone('America/Sao_Paulo')->format('d/m H:i') ?? '';
        $quem = match (true) {
            $message->direction === 'inbound' => 'cliente',
            in_array($message->sent_by, [null, '', 'manuela'], true) => 'você (Manuela)',
            in_array(Str::lower((string) $message->sent_by), ['system', 'sistema', 'claude'], true) => 'mensagem automática da loja',
            default => $message->sent_by.', pessoa do time da loja',
        };

        return "[{$quando} · {$quem}] ";
    }

    /** Tira o rótulo "[30/11 09:05 · ...]" se a IA copiar no começo da resposta. */
    public static function semRotulo(string $texto): string
    {
        return trim((string) preg_replace('/^(\s*\[\d{2}\/\d{2} \d{2}:\d{2}[^\]]*\]\s*)+/u', '', $texto));
    }

    /** Mídia vira descrição entre colchetes; áudio transcrito vai como texto. */
    private function content(WhatsAppMessage $message): string
    {
        if ($message->type === 'text') {
            return (string) $message->body;
        }

        if ($transcription = $message->payload['transcription'] ?? null) {
            return "[áudio do cliente, transcrito] {$transcription}";
        }

        if ($message->type === 'image' && isset($message->payload['visao'])) {
            $v = $message->payload['visao'];
            $legenda = trim((string) $message->body);
            $foto = '[cliente enviou uma FOTO'.($v['descricao'] ? " de: {$v['descricao']}" : '').'.';
            $foto .= $v['produto_id']
                ? " É o produto da loja \"{$v['nome']}\" (origem loja, id {$v['produto_id']}) — a ficha dele é o produto em conversa agora; estoque só dela.]"
                : ' Não foi possível identificar o produto da foto no catálogo. NÃO use o produto falado antes: pergunte com gentileza qual é o produto (nome ou link).]';

            return $legenda !== '' ? "{$foto} Legenda: {$legenda}" : $foto;
        }

        return '[cliente enviou '.$message->preview().']';
    }

    private function endpoint(): string
    {
        $base = rtrim((string) config('services.whatsapp.manuela_url'), '/');

        return Str::endsWith($base, '/chat/completions') ? $base : $base.'/chat/completions';
    }
}
