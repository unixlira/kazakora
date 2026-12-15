<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Leve junto" (order bump) no pagamento do checkout do site (pedido do Lira
 * 15/12/2026): Mini Power Bank 10000mAh, 1 unidade por R$ 49,90 ou 2 por
 * R$ 79,90, em todos os produtos.
 *
 * Tabela simples para trocar produto e preços sem mexer em código (ver
 * `php artisan loja:leve-junto`): o checkout mostra a primeira oferta ativa
 * (menor ordem) que serve para o carrinho. order_items.order_bump_id marca o
 * item que entrou pelo "Leve junto", para medir quanto a oferta vende.
 */
return new class extends Migration
{
    private const POWER_BANK_ID = 220;

    private const POWER_BANK_SLUG = 'carregador-portatil-celular-mini-power-bank-10000mah-para-iphone-e-tipo-c-com-suporte-compativel-tablet-e-outros';

    public function up(): void
    {
        if (! Schema::hasTable('order_bumps')) {
            Schema::create('order_bumps', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id')->index();
                // Nome curto no cartão do checkout; vazio = nome do produto.
                $table->string('titulo', 120)->nullable();
                // Linha de apoio (ex.: conector sortido).
                $table->string('descricao', 255)->nullable();
                // Preço TOTAL de 1 e de 2 unidades (vazio = sem a opção de 2).
                $table->decimal('preco_1', 10, 2);
                $table->decimal('preco_2', 10, 2)->nullable();
                $table->boolean('ativo')->default(true);
                $table->unsignedSmallInteger('ordem')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('order_items', 'order_bump_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedBigInteger('order_bump_id')->nullable();
            });
        }

        // Oferta de 15/12/2026, só se o produto é o mini power bank de produção.
        $existe = DB::table('products')->where('id', self::POWER_BANK_ID)->where('slug', self::POWER_BANK_SLUG)->exists();
        if ($existe && ! DB::table('order_bumps')->where('product_id', self::POWER_BANK_ID)->exists()) {
            DB::table('order_bumps')->insert([
                'product_id' => self::POWER_BANK_ID,
                'titulo' => 'Mini Power Bank 10000mAh',
                'descricao' => 'Carregue o celular em qualquer lugar. Conector enviado sortido (iPhone ou Tipo-C).',
                'preco_1' => 49.90,
                'preco_2' => 79.90,
                'ativo' => true,
                'ordem' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'order_bump_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropColumn('order_bump_id');
            });
        }

        Schema::dropIfExists('order_bumps');
    }
};
