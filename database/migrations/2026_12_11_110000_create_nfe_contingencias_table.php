<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contingência SVC-AN da NF-e (11/12/2026: SEFAZ-SP fora do ar desde
 * 01:05). Cada entrada em contingência é uma linha; a ativa é a que não tem
 * desativada_em. Fica no banco, e não em cache, para sobreviver a deploy e
 * para o histórico (dhCont e xJust de cada nota saem daqui).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nfe_contingencias')) {
            return;
        }

        Schema::create('nfe_contingencias', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 10);
            $table->unsignedTinyInteger('tp_emis');
            $table->dateTime('desde');
            $table->string('motivo', 256);
            $table->string('ativada_por', 30);
            $table->dateTime('desativada_em')->nullable();
            $table->string('desativada_por', 30)->nullable();
            $table->timestamps();

            $table->index('desativada_em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_contingencias');
    }
};
