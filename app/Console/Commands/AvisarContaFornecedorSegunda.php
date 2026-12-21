<?php

namespace App\Console\Commands;

use App\Modules\Financeiro\Mail\ContaDoFornecedorDaSegunda;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Services\WhatsAppOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Segunda-feira é dia de pagar a Kicool (pedido do Lira em 21/12/2026). Às
 * 08:30, depois de conferir o que as plataformas liberaram, manda UM aviso
 * (e-mail + WhatsApp da Manuela, se a conversa com o Lira estiver aberta):
 *
 *  - "Pague R$ X à Kicool", por dia de retirada (só o que a plataforma já
 *    pagou, compra com prazo vencida ou o que ele decidiu pagar);
 *  - "Em espera: R$ Y" com os motivos (devolução, mediação, cancelamento);
 *  - "Transfira R$ Z do C6 para a Cora": o que caiu − Kicool − DAS − Zion.
 *
 *   php artisan fornecedor:segunda               (confere e avisa)
 *   php artisan fornecedor:segunda --seco        (só mostra)
 *   php artisan fornecedor:segunda --para=x@y    (teste: só e-mail, para outro endereço)
 */
class AvisarContaFornecedorSegunda extends Command
{
    protected $signature = 'fornecedor:segunda
        {--seco : só mostra}
        {--para= : outro destinatário (teste, sem WhatsApp)}';

    protected $description = 'Segunda-feira: quanto pagar à Kicool, o que está em espera e quanto transferir para a Cora';

    public function handle(ContaDoFornecedor $conta, WhatsAppOutbox $outbox): int
    {
        if (! $this->option('seco')) {
            Artisan::call('fornecedor:registrar', ['--embalados' => true]);
            Artisan::call('fornecedor:repasses');
        }

        $aberto = $conta->aberto(today()->subDays(7), today()->subDay());
        // O mesmo número do card "Pagar na segunda" da tela, com a soma de cada dia.
        $aberto['segunda'] = $conta->segunda();
        $aberto['pagar'] = $aberto['segunda']['pagar'];
        $texto = self::texto($aberto);
        $this->line($texto);

        if ($this->option('seco')) {
            return self::SUCCESS;
        }

        $teste = filled($this->option('para'));
        $para = $teste ? [$this->option('para')] : array_filter(array_map('trim', explode(',', (string) config('loja.email_relatorios'))));
        Mail::to($para)->send(new ContaDoFornecedorDaSegunda($aberto));

        if (! $teste) {
            $this->info('WhatsApp: '.$this->whatsapp($outbox, $texto));
        }

        return self::SUCCESS;
    }

    /** O aviso em texto (WhatsApp e terminal). */
    public static function texto(array $aberto): string
    {
        $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
        $dep = $aberto['deposito'];
        $linhas = ['💸 *Conta da Kicool — segunda '.today()->format('d/m').'*', ''];

        $linhas[] = '✅ *Pague '.$brl($aberto['pagar']).' à Kicool*';
        foreach (self::diasDaSoma($aberto['segunda'] ?? null) as $dia) {
            $linhas[] = '• '.$dia;
        }
        if ((float) $aberto['pagar'] <= 0) {
            $linhas[] = '• nenhuma plataforma liberou venda desde o último pagamento';
        }

        $linhas[] = '';
        $linhas[] = '🟡 *Em espera: '.$brl($aberto['espera']).'* (não pague)';
        foreach (array_slice($aberto['espera_linhas'], 0, 8) as $l) {
            $linhas[] = '• '.($l['pedido'] ? '#'.$l['pedido'].' '.$l['canal_nome'] : ($l['descricao'] ?: 'sem pedido')).': '.$brl($l['custo']).' — '.$l['motivo'];
        }
        if (count($aberto['espera_linhas']) > 8) {
            $linhas[] = '• e mais '.(count($aberto['espera_linhas']) - 8).' na tela';
        }

        $adiantado = $aberto['segunda']['adiantado'] ?? null;
        if ($adiantado && $adiantado['valor'] > 0) {
            $linhas[] = '';
            $linhas[] = '🔵 *Adiantado do C6: '.$brl($adiantado['valor']).'* (já pago à Kicool; volta para o C6 quando a plataforma pagar)';
            foreach ($adiantado['canais'] as $c) {
                $linhas[] = '• '.$c['canal'].': '.$brl($c['valor']);
            }
        }
        $linhas[] = '';
        $linhas[] = '⏳ Esperando a plataforma pagar: '.$brl($aberto['esperando']);
        $linhas[] = '';
        $linhas[] = '🏦 *Separação do que caiu ('.$brl($dep['caiu']).')*';
        $linhas[] = '• Kicool: '.$brl($dep['kicool']);
        if (($dep['reembolso_c6'] ?? 0) > 0) {
            $linhas[] = '• Volta para o C6 (adiantado que a plataforma pagou): '.$brl($dep['reembolso_c6']);
        }
        $linhas[] = '• DAS '.number_format(ContaDoFornecedor::aliquota(), 1, ',', '.').'%: '.$brl($dep['imposto']);
        $linhas[] = '• Zion: '.$brl($dep['zion']).' ('.$brl($dep['zion_fixo']).' fixo da semana + '.$brl($dep['zion_percentual']).' de %)';
        $linhas[] = '👉 *Transfira '.$brl(max(0, $dep['cora'])).' do C6 para a Cora*'.($dep['cora'] < 0 ? ' (a semana fechou no vermelho: '.$brl($dep['cora']).')' : '');
        $linhas[] = '';
        $linhas[] = 'Detalhes: '.rtrim((string) config('app.url'), '/').'/admin/conta-fornecedor';

        return implode("\n", $linhas);
    }

    /**
     * "Ter 22/12: +R$ 300,00 (Mercado Livre R$ 200,00 · Shopee R$ 100,00)", só dias com valor.
     *
     * @return list<string>
     */
    public static function diasDaSoma(?array $segunda): array
    {
        if (! $segunda) {
            return [];
        }
        $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
        $canais = fn (array $c) => $c ? ' ('.implode(' · ', array_map(fn ($x) => $x['canal'].' '.$brl($x['valor']), $c)).')' : '';
        $dias = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        $saida = [];
        if ($segunda['atrasado']['valor'] > 0) {
            $saida[] = 'Atrasado (antes de '.date('d/m', strtotime($segunda['desde'])).'): '.$brl($segunda['atrasado']['valor']).$canais($segunda['atrasado']['canais']);
        }
        foreach ($segunda['dias'] as $d) {
            if ($d['valor'] > 0) {
                $t = strtotime($d['dia']);
                $saida[] = $dias[(int) date('w', $t)].' '.date('d/m', $t).': +'.$brl($d['valor']).$canais($d['canais']);
            }
        }

        return $saida;
    }

    /** Pelo mesmo número que já avisa o Lira (alerta de coleta), só dentro da janela de 24 h. */
    private function whatsapp(WhatsAppOutbox $outbox, string $texto): string
    {
        $config = config('services.whatsapp.alerta_coleta');
        $numero = preg_replace('/\D/', '', (string) ($config['para'] ?? ''));
        if (! ($config['ativo'] ?? false) || $numero === '') {
            return 'desligado';
        }

        try {
            $conversa = WhatsAppConversation::paraNumero($numero, 'kazakora', ['phone' => $numero, 'profile_name' => 'Lira', 'last_message_at' => now(), 'unread_count' => 0]);
            if (! ($conversa->last_customer_message_at?->gt(now()->subHours(24)) ?? false)) {
                return 'fora da janela de 24 h (foi só o e-mail)';
            }

            return $outbox->sendText($conversa, $texto, 'manuela', null, ['origem' => 'conta-fornecedor-segunda'])->status;
        } catch (Throwable $e) {
            report($e);

            return 'falhou';
        }
    }
}
