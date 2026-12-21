<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Mail\RepasseParaFornecedor;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
use App\Modules\Financeiro\Support\RepasseDoPedido;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Todo dia (30/11/2026): procura, pelo número da venda, quais pedidos
 * retirados no fornecedor a plataforma já pagou e manda ao Lira "hoje caiu
 * R$ X dos pedidos vendidos em tal data — pague R$ Y ao fornecedor".
 * Pedido sem repasse fica esperando; pedido cancelado aparece no e-mail
 * para o produto voltar ao fornecedor em vez de ser pago.
 *
 *   php artisan fornecedor:repasses               (confere e avisa)
 *   php artisan fornecedor:repasses --seco        (só mostra, não grava nem manda)
 *   php artisan fornecedor:repasses --para=x@y    (teste: manda o e-mail para outro endereço, sem marcar avisado)
 *   php artisan fornecedor:repasses --avisar      (manda o e-mail do dia, como era até 21/12)
 *
 * Desde 21/12/2026 (tela Conta do fornecedor) a rodada diária só atualiza o
 * que caiu: o aviso sai uma vez por semana, na segunda (fornecedor:segunda),
 * para não somar mais uma mensagem por dia. --avisar mantém o e-mail antigo.
 */
class ConferirRepassesFornecedor extends Command
{
    protected $signature = 'fornecedor:repasses
        {--seco : só mostra}
        {--para= : outro destinatário (teste)}
        {--avisar : manda o e-mail do dia (sem isso, só atualiza)}';

    protected $description = 'Confere o que as plataformas já depositaram dos pedidos retirados no fornecedor e avisa quanto pagar';

    public function handle(RepasseDoPedido $repasses): int
    {
        $abertas = ContaFornecedor::query()->with('order')->whereNotNull('order_id')->whereNull('repasse_em')
            ->whereNull('pago_fornecedor_em')->whereNull('devolvido_fornecedor_em')->get();
        $falhas = [];

        if ($abertas->contains('canal', Order::ORIGIN_SHOPEE)) {
            $desde = Carbon::parse($abertas->where('canal', Order::ORIGIN_SHOPEE)->min('vendido_em') ?? today()->subDays(30))->subDay();
            if ($erro = $repasses->carregarShopee($desde)) {
                $falhas[] = $erro;
            }
        }

        foreach ($abertas as $conta) {
            if (! $conta->order || ! ($achado = $repasses->para($conta->order))) {
                continue;
            }
            $this->line(sprintf('#%d %s: R$ %s em %s (%s)', $conta->order_id, $conta->canal, number_format($achado['valor'], 2, ',', '.'), $achado['em']->format('d/m'), $achado['fonte']));
            if (! $this->option('seco')) {
                $conta->forceFill(['repasse_em' => $achado['em'], 'repasse_valor' => $achado['valor'], 'repasse_fonte' => $achado['fonte']])->save();
            }
        }

        if (! $this->option('seco')) {
            Setting::set(ContaDoFornecedor::CHAVE_ATUALIZADO, now()->toDateTimeString());
        }

        $novos = ContaFornecedor::query()->with('order')->whereNotNull('repasse_em')->whereNull('avisado_em')->orderBy('repasse_em')->get();
        $pendentes = ContaFornecedor::query()->with('order')->whereNotNull('order_id')->whereNull('repasse_em')
            ->whereNull('pago_fornecedor_em')->whereNull('devolvido_fornecedor_em')->orderBy('vendido_em')->get();
        $cancelados = $pendentes->filter(fn ($c) => in_array($c->order?->status, [Order::STATUS_CANCELLED, 'refunded'], true))->values();
        $pendentes = $pendentes->reject(fn ($c) => $cancelados->contains('id', $c->id))->values();

        $this->info(sprintf('%d pedido(s) pagos pela plataforma a avisar (fornecedor R$ %s); %d aguardando; %d cancelado(s).',
            $novos->count(), number_format((float) $novos->sum('custo'), 2, ',', '.'), $pendentes->count(), $cancelados->count()));

        foreach ($falhas as $falha) {
            $this->warn($falha);
        }

        $teste = filled($this->option('para'));
        // Só atualiza (21/12/2026): o aviso é o da segunda-feira (fornecedor:segunda).
        if ($this->option('seco') || (! $this->option('avisar') && ! $teste)
            || ($novos->isEmpty() && $pendentes->isEmpty() && $cancelados->isEmpty() && $falhas === [])) {
            return self::SUCCESS;
        }

        $para = $teste ? [$this->option('para')] : array_filter(array_map('trim', explode(',', (string) config('loja.email_relatorios'))));
        Mail::to($para)->send(new RepasseParaFornecedor($novos, $pendentes, $cancelados, $falhas));

        if (! $teste) {
            ContaFornecedor::query()->whereIn('id', $novos->pluck('id'))->update(['avisado_em' => now()]);
        }

        return self::SUCCESS;
    }
}
