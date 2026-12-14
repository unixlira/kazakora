<?php

namespace Tests\Feature\WhatsApp;

use App\Modules\Catalog\Models\Product;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Services\ManuelaAgentClient;
use App\Modules\WhatsApp\Support\ManuelaComoOLira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Caso da Onira (14/12/2026): pediu presente para o neto de 12 anos e a
 * Manuela só disse que o livro "fica infantil". Agora ela tem a lista de
 * presentes do site por idade e a regra de nunca parar no "não serve".
 */
class ManuelaPresentePorIdadeTest extends TestCase
{
    use RefreshDatabase;

    private function presentes(int $idade): array
    {
        $client = app(ManuelaAgentClient::class);
        $conversa = WhatsAppConversation::create(['wa_id' => '5511999990000', 'phone' => '5511999990000', 'loja' => 'kazakora']);
        $metodo = new \ReflectionMethod($client, 'runTool');

        return $metodo->invoke($client, $conversa, 'sugerir_presente', ['idade' => $idade], null);
    }

    public function test_lista_os_presentes_da_idade_na_ordem_e_sem_os_sem_estoque(): void
    {
        $game = Product::factory()->create(['name' => 'Video Game Portátil', 'is_active' => true, 'stock' => 10]);
        $pistola = Product::factory()->create(['name' => 'Pistola de Água', 'is_active' => true, 'stock' => 0]);
        $trator = Product::factory()->create(['name' => 'Trator de Controle Remoto', 'is_active' => true, 'stock' => 5]);
        config(['manuela_presentes.faixas' => [['de' => 10, 'ate' => 120, 'produtos' => [$game->id, $pistola->id, $trator->id]]]]);

        $resultado = $this->presentes(12);

        $this->assertSame(['Video Game Portátil', 'Trator de Controle Remoto'], array_column($resultado['presentes_na_ordem_de_indicacao'], 'nome'));
        $this->assertStringContainsString('/produtos/', $resultado['presentes_na_ordem_de_indicacao'][0]['link']);
    }

    public function test_sem_lista_para_a_idade_manda_buscar_no_catalogo(): void
    {
        config(['manuela_presentes.faixas' => [['de' => 10, 'ate' => 120, 'produtos' => []]]]);

        $resultado = $this->presentes(3);

        $this->assertSame([], $resultado['presentes_na_ordem_de_indicacao']);
        $this->assertStringContainsString('buscar_produto', $resultado['proximo_passo']);
    }

    public function test_ferramenta_e_regra_estao_no_prompt(): void
    {
        $this->assertContains('sugerir_presente', array_column(ManuelaAgentClient::tools(), 'name'));
        $regra = ManuelaComoOLira::regra('[GERENCIA]', '[HUMANO]');
        $this->assertStringContainsString('NUNCA pare no "não serve"', $regra);
        $this->assertStringContainsString('kazakora.com', $regra);
    }
}
