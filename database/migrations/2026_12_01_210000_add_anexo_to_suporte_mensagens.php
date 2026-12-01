<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Anexo no chat de suporte (Lira 01/12/2026): o atendente manda arquivo (comprovante, nota...) e o cliente baixa.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suporte_mensagens', function (Blueprint $table) {
            $table->string('anexo_path')->nullable()->after('conteudo');
            $table->string('anexo_nome')->nullable()->after('anexo_path');
            $table->string('anexo_mime', 120)->nullable()->after('anexo_nome');
            $table->unsignedInteger('anexo_tamanho')->nullable()->after('anexo_mime');
        });
    }

    public function down(): void
    {
        Schema::table('suporte_mensagens', function (Blueprint $table) {
            $table->dropColumn(['anexo_path', 'anexo_nome', 'anexo_mime', 'anexo_tamanho']);
        });
    }
};
