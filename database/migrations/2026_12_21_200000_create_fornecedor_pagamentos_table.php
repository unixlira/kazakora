<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pagamentos à Kicool (21/12/2026): cada Pix/TED do C6 vira uma linha, e as
 * linhas da conta do fornecedor apontam para o pagamento que as quitou.
 * reembolso_c6_em: item pago antes da plataforma pagar (adiantado); quando o
 * repasse cai, a parte da Kicool volta para o C6 e é acertada na segunda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fornecedor_pagamentos', function (Blueprint $table) {
            $table->id();
            $table->string('fornecedor', 60)->default('Kicool');
            $table->dateTime('pago_em')->index();
            $table->decimal('valor', 12, 2);
            $table->string('conta_origem', 60)->default('C6');
            $table->string('destino', 160)->nullable();
            $table->string('transacao_id', 80)->nullable()->unique();
            $table->string('autenticacao', 80)->nullable();
            $table->string('observacao', 500)->nullable();
            $table->string('registrado_por', 120)->nullable();
            $table->timestamps();
        });

        Schema::table('fornecedor_contas', function (Blueprint $table) {
            $table->foreignId('fornecedor_pagamento_id')->nullable()->after('pago_fornecedor_em')->constrained('fornecedor_pagamentos')->nullOnDelete();
            $table->dateTime('reembolso_c6_em')->nullable()->after('fornecedor_pagamento_id');
        });
    }

    public function down(): void
    {
        Schema::table('fornecedor_contas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fornecedor_pagamento_id');
            $table->dropColumn('reembolso_c6_em');
        });
        Schema::dropIfExists('fornecedor_pagamentos');
    }
};
