<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Notifications\Cliente\SenhaTemporariaEnviada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Botão "Excluir todas" da tela /notificacoes (2026-12-16): apaga do banco de verdade. */
class ExcluirTodasNotificacoesTest extends TestCase
{
    use RefreshDatabase;

    public function test_excluir_todas_apaga_do_banco_so_as_do_usuario(): void
    {
        $eu = User::factory()->create();
        $outro = User::factory()->create();
        $eu->notify(new SenhaTemporariaEnviada);
        $eu->notify(new SenhaTemporariaEnviada);
        $eu->notifications()->first()->markAsRead();
        $outro->notify(new SenhaTemporariaEnviada);

        $this->actingAs($eu)->from('/notificacoes')->delete('/notificacoes/excluir-todas')
            ->assertRedirect('/notificacoes');

        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $eu->id)->count());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $outro->id)->count());
    }

    public function test_excluir_todas_exige_login(): void
    {
        $this->delete('/notificacoes/excluir-todas')->assertRedirect();
        $this->assertGuest();
    }
}
