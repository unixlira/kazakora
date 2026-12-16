<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\Bunny\BunnyStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Tests\TestCase;

/** Sistema > Arquivos (Bunny) (Lira, 15/12/2026). Nada sai para a rede: Http::fake. */
class ArquivosBunnyTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://br.storage.bunnycdn.com/genesis-media';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.bunny' => [
            'host' => 'br.storage.bunnycdn.com',
            'zone' => 'genesis-media',
            'password' => 'chave-de-teste',
            'readonly_password' => null,
        ]]);
        Http::preventStrayRequests();
        $this->withoutVite();
    }

    /** Corpos dos PUT, lidos na hora do envio (os fluxos são fechados logo depois). */
    private array $enviados = [];

    private function guardarPut(ClientRequest $r): void
    {
        if ($r->method() === 'PUT') {
            $this->enviados[$r->url()] = $r->body();
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/bunny-envios'));
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_so_admin_entra_na_tela_e_nas_rotas(): void
    {
        Http::fake();
        $gerente = User::factory()->create(['role' => User::ROLE_MANAGER]);
        $cliente = User::factory()->create(['role' => User::ROLE_CUSTOMER]);

        $this->get('/admin/arquivos-bunny')->assertRedirect();
        $this->actingAs($gerente)->get('/admin/arquivos-bunny')->assertForbidden();
        $this->actingAs($gerente)->getJson('/admin/arquivos-bunny/listar')->assertForbidden();
        $this->actingAs($gerente)->get('/admin/arquivos-bunny/baixar?caminho=a.txt')->assertForbidden();
        $this->actingAs($gerente)->deleteJson('/admin/arquivos-bunny/excluir', ['itens' => [['caminho' => 'a.txt']]])->assertForbidden();
        $this->actingAs($cliente)->getJson('/admin/arquivos-bunny/listar')->assertForbidden();

        Http::assertNothingSent();

        $this->actingAs($this->admin())->get('/admin/arquivos-bunny?pasta=videos')
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Admin/ArquivosBunny/Index', false)
                ->where('pastaInicial', 'videos')
                ->where('configurado', true)
                ->where('zona', 'genesis-media'));
    }

    public function test_lista_pasta_com_pastas_primeiro_e_accesskey_no_cabecalho(): void
    {
        Http::fake([self::BASE.'/videos/' => Http::response([
            ['ObjectName' => 'b.mp4', 'Length' => 2048, 'LastChanged' => '2026-12-15T10:00:00.000', 'IsDirectory' => false, 'Path' => '/genesis-media/videos/'],
            ['ObjectName' => 'antigos', 'Length' => 0, 'LastChanged' => '2026-12-14T10:00:00.000', 'IsDirectory' => true, 'Path' => '/genesis-media/videos/'],
            ['ObjectName' => 'a.png', 'Length' => 10, 'LastChanged' => '2026-12-13T10:00:00.000', 'IsDirectory' => false, 'Path' => '/genesis-media/videos/'],
        ])]);

        $this->actingAs($this->admin())->getJson('/admin/arquivos-bunny/listar?pasta=videos')
            ->assertOk()
            ->assertJsonPath('pasta', 'videos')
            ->assertJsonPath('itens.0.nome', 'antigos')
            ->assertJsonPath('itens.0.pasta', true)
            ->assertJsonPath('itens.1.caminho', 'videos/a.png')
            ->assertJsonPath('itens.2.tamanho', 2048);

        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'GET'
            && $r->url() === self::BASE.'/videos/'
            && $r->header('AccessKey') === ['chave-de-teste']);
    }

    public function test_bloqueia_caminho_com_ponto_ponto_absoluto_e_controle(): void
    {
        Http::fake();
        $admin = $this->actingAs($this->admin());

        $admin->getJson('/admin/arquivos-bunny/listar?pasta=../outra-zona')->assertStatus(422);
        $admin->getJson('/admin/arquivos-bunny/listar?pasta=videos/../../x')->assertStatus(422);
        $admin->get('/admin/arquivos-bunny/baixar?caminho=/etc/passwd')->assertStatus(422);
        $admin->get('/admin/arquivos-bunny/baixar?caminho='.urlencode("a\x00b.txt"))->assertStatus(422);
        $admin->postJson('/admin/arquivos-bunny/mover', ['de' => 'a.txt', 'pasta' => '..', 'nome' => 'b.txt'])->assertStatus(422);
        $admin->postJson('/admin/arquivos-bunny/mover', ['de' => 'a.txt', 'pasta' => '', 'nome' => 'x/../b.txt'])->assertStatus(422);
        $admin->deleteJson('/admin/arquivos-bunny/excluir', ['itens' => [['caminho' => '../genesis-media', 'pasta' => true]]])->assertStatus(422);

        Http::assertNothingSent();

        $this->assertSame('a/b.txt', BunnyStorage::caminho('a/b.txt'));
        $this->assertSame('', BunnyStorage::pasta('/'));
        foreach (['..', 'a/..', 'a//b', 'C:/x', 'a\\b', 'http://x/y', "a\nb", '.'] as $ruim) {
            try {
                BunnyStorage::caminho($ruim);
                $this->fail("Deveria barrar: {$ruim}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_envia_em_pedacos_e_junta_no_bunny_e_apaga_temporarios(): void
    {
        Http::fake(function (ClientRequest $r) {
            $this->guardarPut($r);

            return Http::response('', 201);
        });
        $admin = $this->actingAs($user = $this->admin());
        $id = 'envio-1234-abcd';

        $admin->post('/admin/arquivos-bunny/upload/pedaco', [
            'upload_id' => $id, 'indice' => 1, 'pedaco' => UploadedFile::fake()->createWithContent('1.part', 'MUNDO'),
        ], ['Accept' => 'application/json'])->assertOk();
        $admin->post('/admin/arquivos-bunny/upload/pedaco', [
            'upload_id' => $id, 'indice' => 0, 'pedaco' => UploadedFile::fake()->createWithContent('0.part', 'OLA '),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertDirectoryExists(storage_path("app/bunny-envios/{$user->id}/{$id}"));

        $admin->postJson('/admin/arquivos-bunny/upload/finalizar', [
            'upload_id' => $id, 'total' => 2, 'pasta' => 'videos/dez', 'nome' => 'meu vídeo.txt',
        ])->assertOk()->assertJsonPath('caminho', 'videos/dez/meu vídeo.txt');

        $this->assertSame([self::BASE.'/videos/dez/meu%20v%C3%ADdeo.txt' => 'OLA MUNDO'], $this->enviados);
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'PUT' && $r->header('AccessKey') === ['chave-de-teste']);
        $this->assertDirectoryDoesNotExist(storage_path("app/bunny-envios/{$user->id}/{$id}"));
    }

    public function test_finalizar_sem_todos_os_pedacos_nao_envia(): void
    {
        Http::fake();
        $admin = $this->actingAs($this->admin());
        $admin->post('/admin/arquivos-bunny/upload/pedaco', [
            'upload_id' => 'envio-faltando', 'indice' => 0, 'pedaco' => UploadedFile::fake()->createWithContent('0.part', 'x'),
        ], ['Accept' => 'application/json'])->assertOk();

        $admin->postJson('/admin/arquivos-bunny/upload/finalizar', [
            'upload_id' => 'envio-faltando', 'total' => 2, 'pasta' => '', 'nome' => 'a.bin',
        ])->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_baixa_em_fluxo_com_nome_certo_sem_expor_a_chave(): void
    {
        Http::fake([self::BASE.'/docs/relat%C3%B3rio%20final.pdf' => Http::response('%PDF-conteudo', 200, ['Content-Length' => '13'])]);

        $resposta = $this->actingAs($this->admin())->get('/admin/arquivos-bunny/baixar?caminho='.urlencode('docs/relatório final.pdf'));

        $resposta->assertOk();
        $this->assertSame('%PDF-conteudo', $resposta->streamedContent());
        $this->assertStringStartsWith('attachment;', $resposta->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''relat%C3%B3rio%20final.pdf", $resposta->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $resposta->headers->get('Content-Type'));
        $this->assertNull($resposta->headers->get('AccessKey'));
    }

    public function test_ver_repassa_range_e_html_abre_como_texto(): void
    {
        Http::fake([
            self::BASE.'/v.mp4' => Http::response('abc', 206, ['Content-Range' => 'bytes 0-2/100', 'Content-Length' => '3']),
            self::BASE.'/p.html' => Http::response('<script>alert(1)</script>'),
        ]);
        $admin = $this->actingAs($this->admin());

        $video = $admin->get('/admin/arquivos-bunny/ver?caminho=v.mp4', ['Range' => 'bytes=0-2']);
        $video->assertStatus(206);
        $this->assertSame('bytes 0-2/100', $video->headers->get('Content-Range'));
        $this->assertSame('video/mp4', $video->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $video->headers->get('Content-Disposition'));
        Http::assertSent(fn (ClientRequest $r) => $r->url() === self::BASE.'/v.mp4' && $r->header('Range') === ['bytes=0-2']);

        $html = $admin->get('/admin/arquivos-bunny/ver?caminho=p.html');
        $this->assertStringStartsWith('text/plain', $html->headers->get('Content-Type'));
        $this->assertStringContainsString('sandbox', $html->headers->get('Content-Security-Policy'));
    }

    public function test_renomeia_baixando_subindo_e_apagando_o_antigo(): void
    {
        Http::fake(function (ClientRequest $r) {
            $this->guardarPut($r);

            return match (true) {
                $r->method() === 'GET' && $r->url() === self::BASE.'/fotos/' => Http::response([
                    ['ObjectName' => 'velho.jpg', 'Length' => 4, 'IsDirectory' => false, 'LastChanged' => '2026-12-15T10:00:00'],
                ]),
                $r->method() === 'GET' && $r->url() === self::BASE.'/arquivo/' => Http::response([]),
                $r->method() === 'GET' && $r->url() === self::BASE.'/fotos/velho.jpg' => Http::response('JPEG'),
                $r->method() === 'PUT' && $r->url() === self::BASE.'/arquivo/novo.jpg' => Http::response('', 201),
                $r->method() === 'DELETE' && $r->url() === self::BASE.'/fotos/velho.jpg' => Http::response('', 200),
                default => Http::response('inesperado', 500),
            };
        });

        $this->actingAs($this->admin())->postJson('/admin/arquivos-bunny/mover', [
            'de' => 'fotos/velho.jpg', 'pasta' => 'arquivo', 'nome' => 'novo.jpg',
        ])->assertOk()->assertJsonPath('caminho', 'arquivo/novo.jpg');

        $this->assertSame([self::BASE.'/arquivo/novo.jpg' => 'JPEG'], $this->enviados);
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'DELETE' && $r->url() === self::BASE.'/fotos/velho.jpg');
    }

    public function test_renomear_nao_sobrescreve_destino_existente(): void
    {
        Http::fake([self::BASE.'/' => Http::response([
            ['ObjectName' => 'a.txt', 'Length' => 1, 'IsDirectory' => false],
            ['ObjectName' => 'b.txt', 'Length' => 1, 'IsDirectory' => false],
        ])]);

        $this->actingAs($this->admin())->postJson('/admin/arquivos-bunny/mover', ['de' => 'a.txt', 'pasta' => '', 'nome' => 'b.txt'])
            ->assertStatus(422);

        Http::assertNotSent(fn (ClientRequest $r) => in_array($r->method(), ['PUT', 'DELETE'], true));
    }

    public function test_apaga_arquivo_e_pasta_em_lote(): void
    {
        Http::fake([self::BASE.'/*' => Http::response('', 200)]);

        $this->actingAs($this->admin())->deleteJson('/admin/arquivos-bunny/excluir', ['itens' => [
            ['caminho' => 'videos/a.mp4', 'pasta' => false],
            ['caminho' => 'antigos', 'pasta' => true],
        ]])->assertOk()->assertJsonPath('apagados', 2);

        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'DELETE' && $r->url() === self::BASE.'/videos/a.mp4');
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'DELETE' && $r->url() === self::BASE.'/antigos/');
    }

    public function test_conta_itens_dentro_da_pasta_para_o_aviso(): void
    {
        Http::fake([
            self::BASE.'/p/' => Http::response([
                ['ObjectName' => 'sub', 'Length' => 0, 'IsDirectory' => true],
                ['ObjectName' => 'a.txt', 'Length' => 5, 'IsDirectory' => false],
            ]),
            self::BASE.'/p/sub/' => Http::response([
                ['ObjectName' => 'b.txt', 'Length' => 7, 'IsDirectory' => false],
            ]),
        ]);

        $this->actingAs($this->admin())->getJson('/admin/arquivos-bunny/contar?caminho=p')
            ->assertOk()
            ->assertJson(['itens' => 3, 'arquivos' => 2, 'pastas' => 1, 'bytes' => 12, 'completo' => true]);
    }

    public function test_edita_conteudo_de_texto_pequeno(): void
    {
        Http::fake(function (ClientRequest $r) {
            $this->guardarPut($r);

            return $r->method() === 'GET' ? Http::response("linha 1\n") : Http::response('', 201);
        });
        $admin = $this->actingAs($this->admin());

        $admin->getJson('/admin/arquivos-bunny/conteudo?caminho=legendas/a.srt')->assertOk()->assertJsonPath('conteudo', "linha 1\n");
        $admin->putJson('/admin/arquivos-bunny/conteudo', ['caminho' => 'legendas/a.srt', 'conteudo' => "linha nova\n"])->assertOk();
        $admin->putJson('/admin/arquivos-bunny/conteudo', ['caminho' => 'video.mp4', 'conteudo' => 'x'])->assertStatus(422);

        $this->assertSame([self::BASE.'/legendas/a.srt' => "linha nova\n"], $this->enviados);
    }

    public function test_cria_pasta(): void
    {
        Http::fake([
            self::BASE.'/videos/' => Http::response([]),
            self::BASE.'/videos/novos/' => Http::response('', 201),
        ]);

        $this->actingAs($this->admin())->postJson('/admin/arquivos-bunny/pasta', ['pasta' => 'videos', 'nome' => 'novos'])
            ->assertOk()->assertJsonPath('caminho', 'videos/novos');

        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'PUT' && $r->url() === self::BASE.'/videos/novos/');
    }

    public function test_sem_senha_configurada_avisa_e_nao_chama_o_bunny(): void
    {
        Http::fake();
        config(['services.bunny.password' => null]);

        $this->actingAs($this->admin())->getJson('/admin/arquivos-bunny/listar')->assertStatus(503);
        Http::assertNothingSent();
    }
}
