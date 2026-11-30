<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O que vai dentro de cada kit (pedido do Lira 30/11/2026, depois de um kit
 * separado errado na expedição, pedido #4731): lista de {nome, quantidade}
 * por unidade do kit. O KoraSync e a etiqueta da KazaKora mostram cada
 * produto e a quantidade, para quem separa não depender do nome do anúncio.
 *
 * Só kits com produtos DIFERENTES na caixa, ou o mesmo produto em mais de uma
 * unidade (kit 2, kit 3). Conjunto vendido numa caixa só (Kit 3 Cestos, Kit
 * 168 canetas, blocos magnéticos) não é kit para separar.
 */
return new class extends Migration
{
    /** @var array<int, list<array{nome: string, quantidade: int}>> */
    private const KITS = [
        // Livro falante (pai 620): conforme o nome de cada variação.
        621 => [['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1], ['nome' => 'Quebra-Cabeça Magnético', 'quantidade' => 1]],
        622 => [['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1], ['nome' => 'Lousa Mágica LED', 'quantidade' => 1], ['nome' => 'Quebra-Cabeça Magnético', 'quantidade' => 1]],
        626 => [['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1], ['nome' => 'Lousa Mágica LED', 'quantidade' => 1]],
        213 => [['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1], ['nome' => 'Lousa Mágica LED', 'quantidade' => 1]],
        // Ferramentas com brinde na mesma caixa.
        520 => [['nome' => 'Parafusadeira 48V (maleta, 2 baterias)', 'quantidade' => 1], ['nome' => 'Fone Bluetooth', 'quantidade' => 1]],
        521 => [['nome' => 'Parafusadeira 48V (maleta, 2 baterias)', 'quantidade' => 1], ['nome' => 'Chave de Pia 8 em 1', 'quantidade' => 1]],
        524 => [['nome' => 'Parafusadeira 48V (maleta, 2 baterias)', 'quantidade' => 1], ['nome' => 'Chave de Pia 8 em 1', 'quantidade' => 1]],
        623 => [['nome' => 'Compressor de Ar 4 em 1', 'quantidade' => 1], ['nome' => 'Kit Reparo de Pneu', 'quantidade' => 1], ['nome' => 'Chave Catraca para Macaco', 'quantidade' => 1]],
        // Kit criador de conteúdo.
        203 => [['nome' => 'Ring Light 10" com tripé', 'quantidade' => 1], ['nome' => 'Microfone de Lapela Tipo C', 'quantidade' => 1]],
        205 => [['nome' => 'Ring Light 10" com tripé', 'quantidade' => 1], ['nome' => 'Microfone de Lapela iPhone', 'quantidade' => 1]],
        // Mesmo produto em mais de uma unidade.
        516 => [['nome' => 'Travesseiro Cervical Borboleta', 'quantidade' => 2]],
        522 => [['nome' => 'Moedor de Grãos 110V', 'quantidade' => 2]],
        523 => [['nome' => 'Moedor de Grãos 110V', 'quantidade' => 3]],
        624 => [['nome' => 'Microfone de Lapela Tipo C', 'quantidade' => 2]],
        625 => [['nome' => 'Microfone de Lapela iPhone', 'quantidade' => 2]],
        201 => [['nome' => 'Microfone de Lapela Sem Fio', 'quantidade' => 2]],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'kit_itens')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('kit_itens')->nullable()->after('escada_kits');
            });
        }

        foreach (self::KITS as $id => $itens) {
            DB::table('products')->where('id', $id)->whereNull('kit_itens')
                ->update(['kit_itens' => json_encode($itens, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'kit_itens')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('kit_itens'));
        }
    }
};
