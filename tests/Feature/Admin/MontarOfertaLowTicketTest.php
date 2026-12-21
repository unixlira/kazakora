<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Admin\Models\PdfOferta;
use App\Modules\Admin\Support\LowTicket\ChecklistPaginaDeVendas;
use App\Modules\Admin\Support\LowTicket\FunilKorachekout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Montar oferta low ticket (2026-12-21): checklist da página, funil lido do
 * catálogo do korachekout e campanha de teste do método do Guilherme Emanoel.
 */
class MontarOfertaLowTicketTest extends TestCase
{
    use RefreshDatabase;

    private string $korachekout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->korachekout = sys_get_temp_dir().'/korachekout-teste-'.uniqid();
        mkdir($this->korachekout.'/secure/app', 0777, true);
        file_put_contents($this->korachekout.'/secure/app/catalogo_infoprodutos.php', <<<'PHP'
<?php
declare(strict_types=1);
function catalogo_infoprodutos(): array
{
    $b = fn ($id, $p) => ['id' => $id, 'nome' => ['es' => 'Bump '.$id], 'preco' => $p];
    return [
        'z-man' => ['ativo' => true, 'nome' => 'Z-MAN', 'preco' => 590, 'garantia_dias' => 7, 'bumps' => [$b('a', 490), $b('b', 490), $b('c', 390), $b('d', 690)]],
        'z-man-completo' => ['ativo' => true, 'nome' => 'Z-MAN Completa', 'preco' => 1590, 'banner_tema' => 'z-man-completo'],
        'z-man-completo-especial' => ['ativo' => true, 'nome' => 'Z-MAN Completa especial', 'preco' => 990, 'banner_tema' => 'z-man-completo'],
        'z-man-coach-ia' => ['ativo' => true, 'nome' => 'Coach IA', 'preco' => 1790, 'banner_tema' => 'z-man-coach-ia'],
        'z-man-coach-ia-especial' => ['ativo' => true, 'nome' => 'Coach IA especial', 'preco' => 990, 'banner_tema' => 'z-man-coach-ia'],
        'z-man-vitalidad' => ['ativo' => false, 'nome' => 'Vitalidad', 'preco' => 900],
        'agenda' => ['ativo' => true, 'nome' => 'Agenda', 'preco' => 700, 'garantia_dias' => 7],
        'agenda-editable' => ['ativo' => true, 'nome' => 'Agenda editable', 'preco' => 1700, 'banner_tema' => 'agenda'],
        'agenda-portadas' => ['ativo' => true, 'nome' => 'Portadas', 'preco' => 900, 'banner_tema' => 'agenda'],
    ];
}
PHP);
        file_put_contents($this->korachekout.'/secure/app/catalogo.php', <<<'PHP'
<?php
declare(strict_types=1);
function catalogo(): array { return catalogo_infoprodutos(); }
function usd(int $c): string { return 'US$ '.$c; }
PHP);
        config(['services.korachekout.caminho' => $this->korachekout]);
        config(['services.korachekout.paginas_permitidas' => ['digitalmktseller.com']]);
        config(['services.korachekout.cotacao_usd_brl' => 5.6]);
    }

    private function pagina(string $topo = '', string $h1 = 'Pierde la timidez en 7 días'): string
    {
        return <<<HTML
<html><body>
<header><div class="faixa">{$topo} Acceso inmediato · Garantía de 7 días</div></header>
<h1>{$h1}</h1>
<img src="/img/z-man/mk-entrada-400.webp" alt="Libro Z-MAN Habla sin miedo">
<h2>Para quién es</h2>
<h2>Lo que cambia cuando practicas</h2>
<h2>Todo lo que recibes</h2>
<h2>Los bonos de la Edición Completa</h2>
<h2>Mira por dentro</h2><div style="scroll-snap-type:x mandatory"><img src="a.webp"><img src="b.webp"></div>
<h2>Garantía total de 7 días</h2><p>Tienes 7 días de garantía para pedir tu dinero.</p>
<h2>Preguntas frecuentes</h2><details><summary>¿Cómo recibo?</summary></details>
<script>var x = "solo hoy";</script>
</body></html>
HTML;
    }

    public function test_checklist_acha_as_secoes_e_aponta_a_faixa_sem_prazo(): void
    {
        $checklist = app(ChecklistPaginaDeVendas::class);

        $sem = $checklist->analisar('https://digitalmktseller.com/z-man/', $this->pagina());
        $this->assertSame(9, $sem['achadas']);
        $falta = collect($sem['secoes'])->where('ok', false)->pluck('chave')->all();
        $this->assertSame(['faixa'], $falta, 'texto dentro de <script> não conta como faixa');

        $com = $checklist->analisar('https://digitalmktseller.com/z-man/', $this->pagina('Solo hoy:'));
        $this->assertSame(10, $com['achadas']);

        $pdf = $checklist->analisar('https://digitalmktseller.com/z-man/', $this->pagina('Solo hoy:', 'Guía PDF para perder la timidez'));
        $this->assertFalse(collect($pdf['secoes'])->firstWhere('chave', 'headline')['ok'], 'headline com "PDF" vende o formato');
    }

    public function test_so_confere_paginas_nossas_em_https(): void
    {
        Http::fake();
        $checklist = app(ChecklistPaginaDeVendas::class);

        $this->assertTrue($checklist->permitida('https://digitalmktseller.com/z-man/'));
        $this->assertTrue($checklist->permitida('https://www.digitalmktseller.com/z-man/'));
        $this->assertFalse($checklist->permitida('http://digitalmktseller.com/z-man/'));
        $this->assertFalse($checklist->permitida('https://digitalmktseller.com.evil.io/'));
        $this->assertFalse($checklist->permitida('https://169.254.169.254/latest/meta-data'));
        $this->assertFalse($checklist->permitida('https://digitalmktseller.com:8443/'));

        $r = $checklist->conferir('https://concorrente.com/oferta');
        $this->assertFalse($r['ok']);
        Http::assertNothingSent();
    }

    public function test_funil_reconhece_completa_popup_bumps_upsell_e_downsell(): void
    {
        $funis = app(FunilKorachekout::class);
        $catalogo = $funis->catalogo();
        $this->assertNotNull($catalogo, 'o catálogo é lido por um processo PHP separado');

        $this->assertSame(['agenda', 'z-man'], collect($funis->principais($catalogo))->pluck('slug')->sort()->values()->all());

        $f = $funis->funil('z-man', $catalogo);
        $etapas = collect($f['etapas'])->keyBy('chave');
        $this->assertSame('z-man-completo', $etapas['completa']['slug']);
        $this->assertSame('z-man-completo-especial', $etapas['popup']['slug']);
        $this->assertTrue($etapas['bumps']['ok']);
        $this->assertCount(4, $etapas['bumps']['itens']);
        $this->assertSame('z-man-coach-ia', $etapas['upsell']['slug']);
        $this->assertSame('z-man-coach-ia-especial', $etapas['downsell']['slug']);
        $this->assertSame([], $f['faltando']);
        $this->assertSame(5.9, $f['ticket']['entrada']);
        $this->assertEqualsWithDelta(15.9 + 20.6 + 17.9, $f['ticket']['maximo'], 0.001);
        $this->assertEqualsWithDelta(5.9 + 0.3 * 17.9, $f['ticket']['upsell30'], 0.001);

        $agenda = $funis->funil('agenda', $catalogo);
        $this->assertSame('agenda-editable', collect($agenda['etapas'])->firstWhere('chave', 'upsell')['slug']);
        $this->assertSame('agenda-portadas', collect($agenda['etapas'])->firstWhere('chave', 'downsell')['slug']);
        $this->assertContains('Order bumps (3 ou mais)', $agenda['faltando']);
        $this->assertContains('Popup de upgrade', $agenda['faltando']);
    }

    public function test_tela_vem_preenchida_com_o_concorrente_escolhido(): void
    {
        Http::fake(['digitalmktseller.com/*' => Http::response($this->pagina())]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $oferta = PdfOferta::create([
            'chave' => 'whatsapp:1', 'radar' => 'low-ticket-latam', 'nome' => 'Inteligencia Social', 'nicho' => 'Comunicação e autoconfiança masculina',
            'anunciante' => 'Lobo en crecimiento', 'preco_usd' => 5.9, 'formato' => 'minidrama_ia', 'destino' => 'whatsapp', 'anuncios_ativos' => 910, 'dias_rodando' => 16,
        ]);

        $this->actingAs($admin)->get('/admin/pdf-oportunidades/montar-oferta?oferta='.$oferta->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/PdfOpportunities/MontarOferta', false)
                ->where('produto', 'z-man')
                ->where('url', 'https://digitalmktseller.com/z-man/')
                ->where('pagina.achadas', 9)
                ->where('funil.slug', 'z-man')
                ->where('referencia.formatoNome', 'Minidrama de IA')
                ->where('referencia.destino', 'whatsapp')
                ->where('campanha.verbaTotal', 630)
                ->where('campanha.corteReais', 100));
    }

    public function test_sem_relatorios_view_nao_entra(): void
    {
        $assinante = User::factory()->create(['role' => User::ROLE_SUBSCRIBER]);
        DB::table('role_permissions')->where('role', User::ROLE_SUBSCRIBER)->where('permission', 'relatorios.view')->update(['granted' => false]);

        $this->actingAs($assinante)->get('/admin/pdf-oportunidades/montar-oferta')->assertForbidden();
    }
}
