<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\Bunny\BunnyNaoConfigurado;
use App\Services\Bunny\BunnyNaoEncontrado;
use App\Services\Bunny\BunnyStorage;
use GuzzleHttp\Psr7\AppendStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Sistema > Arquivos (Bunny) (Lira, 15/12/2026): "tela no painel que manda
 * upload para o bunny e faz download também, listagem de arquivos, editar,
 * ver e deletar; ao deletar, modal de aviso". Só admin.
 *
 * O navegador nunca fala com o Bunny: tudo passa por aqui (a AccessKey fica
 * no servidor). Upload vai em pedaços (o nginx/PHP de produção aceita 64 MB
 * por requisição): cada pedaço fica em storage/app/bunny-envios/<usuário>/<id>/
 * e, no fim, os pedaços sobem juntos ao Bunny num fluxo só (AppendStream),
 * sem montar o arquivo inteiro de novo no disco nem na memória.
 */
class ArquivosBunnyController extends Controller
{
    /** Arquivos de texto que dá para editar na tela (até 1 MB). */
    public const TEXTO_EDITAVEL = ['txt', 'md', 'json', 'csv', 'srt', 'vtt', 'html', 'htm', 'xml', 'yml', 'yaml', 'log', 'css', 'js'];

    public const LIMITE_TEXTO = 1048576;

    /** Tamanho máximo de cada pedaço aceito (KB); o front manda 16 MB. */
    private const PEDACO_MAX_KB = 30720;

    public function __construct(private readonly BunnyStorage $bunny) {}

    public function index(Request $request): Response
    {
        try {
            $pasta = BunnyStorage::pasta($request->query('pasta'));
        } catch (InvalidArgumentException) {
            $pasta = '';
        }

        return Inertia::render('Admin/ArquivosBunny/Index', [
            'pastaInicial' => $pasta,
            'configurado' => $this->bunny->configurado(),
            'zona' => (string) config('services.bunny.zone'),
            'textoEditavel' => self::TEXTO_EDITAVEL,
            'limiteTexto' => self::LIMITE_TEXTO,
        ]);
    }

    public function listar(Request $request): JsonResponse
    {
        return $this->tentar(function () use ($request) {
            $pasta = BunnyStorage::pasta($request->query('pasta'));

            return response()->json(['pasta' => $pasta, 'itens' => $this->bunny->listar($pasta)]);
        });
    }

    /** Quantos itens há dentro de uma pasta (para o aviso de exclusão). */
    public function contar(Request $request): JsonResponse
    {
        return $this->tentar(function () use ($request) {
            return response()->json($this->bunny->contar(BunnyStorage::caminho($request->query('caminho'))));
        });
    }

    public function criarPasta(Request $request): JsonResponse
    {
        $request->validate(['pasta' => ['nullable', 'string'], 'nome' => ['required', 'string', 'max:255']]);

        return $this->tentar(function () use ($request) {
            $caminho = BunnyStorage::juntar(BunnyStorage::pasta($request->input('pasta')), BunnyStorage::nome($request->input('nome')));
            if ($this->bunny->item($caminho)) {
                return response()->json(['message' => 'Já existe um item com esse nome aqui.'], 422);
            }
            $this->bunny->criarPasta($caminho);
            $this->registrar($request, 'criou a pasta', $caminho);

            return response()->json(['caminho' => $caminho]);
        });
    }

    /** Recebe um pedaço do upload e guarda no disco do servidor. */
    public function pedaco(Request $request): JsonResponse
    {
        $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'indice' => ['required', 'integer', 'min:0', 'max:99999'],
            'pedaco' => ['required', 'file', 'max:'.self::PEDACO_MAX_KB],
        ]);

        $dir = $this->pastaDoEnvio($request, $request->input('upload_id'));
        File::ensureDirectoryExists($dir, 0700);
        $request->file('pedaco')->move($dir, sprintf('%05d.part', (int) $request->input('indice')));

        return response()->json(['ok' => true]);
    }

    /** Junta os pedaços e manda ao Bunny num fluxo só; apaga os temporários. */
    public function finalizar(Request $request): JsonResponse
    {
        $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'total' => ['required', 'integer', 'min:1', 'max:100000'],
            'pasta' => ['nullable', 'string'],
            'nome' => ['required', 'string', 'max:255'],
        ]);

        $dir = $this->pastaDoEnvio($request, $request->input('upload_id'));
        @set_time_limit(0); // arquivo grande subindo ao Bunny

        try {
            return $this->tentar(function () use ($request, $dir) {
                $caminho = BunnyStorage::juntar(BunnyStorage::pasta($request->input('pasta')), BunnyStorage::nome($request->input('nome')));
                $total = (int) $request->input('total');

                $abertos = [];
                $fluxo = new AppendStream;
                try {
                    for ($i = 0; $i < $total; $i++) {
                        $parte = sprintf('%s/%05d.part', $dir, $i);
                        if (! is_file($parte)) {
                            return response()->json(['message' => 'Faltou um pedaço do arquivo ('.($i + 1)." de {$total}). Envie de novo."], 422);
                        }
                        $abertos[] = $h = fopen($parte, 'rb');
                        $fluxo->addStream(Utils::streamFor($h));
                    }
                    $this->bunny->enviar($caminho, $fluxo);
                } finally {
                    $fluxo->close();
                    foreach ($abertos as $h) {
                        if (is_resource($h)) {
                            fclose($h);
                        }
                    }
                }

                $this->registrar($request, 'enviou', $caminho);

                return response()->json(['caminho' => $caminho]);
            });
        } finally {
            File::deleteDirectory($dir);
            $this->limparEnviosAntigos();
        }
    }

    /** O navegador desistiu (erro ou cancelar): apaga os pedaços já enviados. */
    public function cancelar(Request $request): JsonResponse
    {
        $request->validate(['upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/']]);
        File::deleteDirectory($this->pastaDoEnvio($request, $request->input('upload_id')));

        return response()->json(['ok' => true]);
    }

    public function baixar(Request $request): StreamedResponse|JsonResponse
    {
        return $this->proxy($request, 'attachment');
    }

    public function ver(Request $request): StreamedResponse|JsonResponse
    {
        return $this->proxy($request, 'inline');
    }

    public function conteudo(Request $request): JsonResponse
    {
        return $this->tentar(function () use ($request) {
            $caminho = BunnyStorage::caminho($request->query('caminho'));
            if (! $this->editavel($caminho)) {
                return response()->json(['message' => 'Esse tipo de arquivo não é editável aqui.'], 422);
            }
            $texto = $this->bunny->lerTexto($caminho, self::LIMITE_TEXTO);
            if ($texto === null) {
                return response()->json(['message' => 'Arquivo maior que 1 MB: baixe para editar.'], 422);
            }
            if (! mb_check_encoding($texto, 'UTF-8')) {
                return response()->json(['message' => 'O arquivo não está em UTF-8: baixe para editar.'], 422);
            }

            return response()->json(['conteudo' => $texto]);
        });
    }

    public function salvarConteudo(Request $request): JsonResponse
    {
        $request->validate(['caminho' => ['required', 'string'], 'conteudo' => ['present', 'nullable', 'string']]);

        return $this->tentar(function () use ($request) {
            $caminho = BunnyStorage::caminho($request->input('caminho'));
            // Do corpo cru: o TrimStrings tiraria a quebra de linha do fim e os espaços do começo.
            $cru = json_decode($request->getContent(), true);
            $texto = is_array($cru) && is_string($cru['conteudo'] ?? null) ? $cru['conteudo'] : (string) $request->input('conteudo');
            if (! $this->editavel($caminho)) {
                return response()->json(['message' => 'Esse tipo de arquivo não é editável aqui.'], 422);
            }
            if (strlen($texto) > self::LIMITE_TEXTO) {
                return response()->json(['message' => 'O texto passou de 1 MB.'], 422);
            }
            $this->bunny->enviar($caminho, $texto);
            $this->registrar($request, 'editou o conteúdo de', $caminho);

            return response()->json(['caminho' => $caminho]);
        });
    }

    /** Renomear e/ou mover um arquivo (pasta nova e/ou nome novo). */
    public function mover(Request $request): JsonResponse
    {
        $request->validate(['de' => ['required', 'string'], 'pasta' => ['nullable', 'string'], 'nome' => ['required', 'string', 'max:255']]);

        return $this->tentar(function () use ($request) {
            $de = BunnyStorage::caminho($request->input('de'));
            $para = BunnyStorage::juntar(BunnyStorage::pasta($request->input('pasta')), BunnyStorage::nome($request->input('nome')));
            if ($de === $para) {
                return response()->json(['caminho' => $para]);
            }

            $origem = $this->bunny->item($de);
            if (! $origem) {
                return response()->json(['message' => 'Arquivo não encontrado no Bunny.'], 404);
            }
            if ($origem['pasta']) {
                return response()->json(['message' => 'Só arquivos podem ser renomeados ou movidos.'], 422);
            }
            if ($this->bunny->item($para)) {
                return response()->json(['message' => 'Já existe um item com esse nome no destino.'], 422);
            }

            @set_time_limit(0); // baixa e sobe o arquivo inteiro
            $this->bunny->mover($de, $para);
            $this->registrar($request, "moveu {$de} para", $para);

            return response()->json(['caminho' => $para]);
        });
    }

    /** Exclui um ou vários itens (pasta = tudo dentro). A confirmação é no modal. */
    public function excluir(Request $request): JsonResponse
    {
        $request->validate([
            'itens' => ['required', 'array', 'min:1', 'max:500'],
            'itens.*.caminho' => ['required', 'string'],
            'itens.*.pasta' => ['boolean'],
        ]);

        return $this->tentar(function () use ($request) {
            $itens = collect($request->input('itens'))->map(fn ($i) => [
                'caminho' => BunnyStorage::caminho($i['caminho']),
                'pasta' => (bool) ($i['pasta'] ?? false),
            ]);

            $falhas = [];
            foreach ($itens as $item) {
                try {
                    $this->bunny->apagar($item['caminho'], $item['pasta']);
                    $this->registrar($request, $item['pasta'] ? 'apagou a pasta' : 'apagou', $item['caminho']);
                } catch (BunnyNaoConfigurado $e) {
                    throw $e;
                } catch (Throwable $e) {
                    $falhas[] = ['caminho' => $item['caminho'], 'erro' => $e->getMessage()];
                }
            }

            return response()->json([
                'apagados' => $itens->count() - count($falhas),
                'falhas' => $falhas,
            ], $falhas ? 207 : 200);
        });
    }

    private function proxy(Request $request, string $disposicao): StreamedResponse|JsonResponse
    {
        return $this->tentar(function () use ($request, $disposicao) {
            $caminho = BunnyStorage::caminho($request->query('caminho'));
            $resposta = $this->bunny->abrir($caminho, $disposicao === 'inline' ? $request->header('Range') : null);
            $corpo = $resposta->toPsrResponse()->getBody();

            $nome = basename($caminho);
            $tipo = $this->tipo($nome);
            $headers = [
                'Content-Type' => $tipo,
                'Content-Disposition' => HeaderUtils::makeDisposition($disposicao, $nome, $this->nomeAscii($nome)),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
                'Accept-Ranges' => 'bytes',
            ];
            // Arquivo do Bunny aberto no admin nunca roda script na sessão do painel.
            // O PDF fica de fora: o Chrome não abre PDF com CSP sandbox.
            if ($tipo !== 'application/pdf') {
                $headers['Content-Security-Policy'] = "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'";
            }
            foreach (['Content-Length', 'Content-Range'] as $h) {
                if ($resposta->header($h) !== '') {
                    $headers[$h] = $resposta->header($h);
                }
            }

            return new StreamedResponse(function () use ($corpo) {
                @set_time_limit(0);
                while (! $corpo->eof()) {
                    echo $corpo->read(262144);
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                    if (connection_aborted()) {
                        break;
                    }
                }
                $corpo->close();
            }, in_array($resposta->status(), [206, 416], true) ? $resposta->status() : 200, $headers);
        });
    }

    /** Tipo para o navegador. HTML/SVG/XML abrem como texto (nunca executam no admin). */
    private function tipo(string $nome): string
    {
        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        if (in_array($ext, ['html', 'htm', 'xhtml', 'xml', 'js', 'mjs', 'php', 'css', 'txt', 'md', 'csv', 'srt', 'vtt', 'log', 'yml', 'yaml', 'json'], true)) {
            return $ext === 'json' ? 'application/json; charset=utf-8' : 'text/plain; charset=utf-8';
        }
        // Mídia comum com o tipo que o <video>/<audio> do navegador espera
        // (o Symfony dá application/mp4 primeiro para .mp4).
        $midia = [
            'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
            'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
            'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'flac' => 'audio/flac', 'pdf' => 'application/pdf',
        ];

        return $midia[$ext] ?? MimeTypes::getDefault()->getMimeTypes($ext)[0] ?? 'application/octet-stream';
    }

    private function nomeAscii(string $nome): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', Str::ascii($nome)) ?? 'arquivo';

        return str_replace(['/', '\\', '%', '"'], '_', $ascii) ?: 'arquivo';
    }

    private function editavel(string $caminho): bool
    {
        return in_array(strtolower(pathinfo($caminho, PATHINFO_EXTENSION)), self::TEXTO_EDITAVEL, true);
    }

    private function pastaDoEnvio(Request $request, string $uploadId): string
    {
        return storage_path('app/bunny-envios/'.(int) $request->user()->id.'/'.$uploadId);
    }

    /** Envio largado no meio (aba fechada): some depois de um dia. */
    private function limparEnviosAntigos(): void
    {
        $raiz = storage_path('app/bunny-envios');
        if (! is_dir($raiz)) {
            return;
        }
        foreach (File::directories($raiz) as $usuario) {
            foreach (File::directories($usuario) as $envio) {
                if (filemtime($envio) < time() - 86400) {
                    File::deleteDirectory($envio);
                }
            }
        }
    }

    private function registrar(Request $request, string $acao, string $caminho): void
    {
        Log::info("Arquivos Bunny: {$request->user()->email} {$acao} {$caminho}");
    }

    /**
     * @param  callable(): (JsonResponse|StreamedResponse)  $acao
     */
    private function tentar(callable $acao): JsonResponse|StreamedResponse
    {
        try {
            return $acao();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (BunnyNaoConfigurado $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (BunnyNaoEncontrado $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => $e->getMessage() ?: 'Falha ao falar com o Bunny.'], 502);
        }
    }
}
