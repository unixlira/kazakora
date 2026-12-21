@extends('emails.layout')

@php
    $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
    $dep = $aberto['deposito'];
    $td = 'padding:7px 8px;border-bottom:1px solid #e5e7eb;font-size:13px;vertical-align:top;color:#111827;';
@endphp

@section('title', 'Conta da Kicool')
@section('preheader', 'Pague '.$brl($aberto['pagar']).' à Kicool e transfira '.$brl(max(0, $dep['cora'])).' para a Cora')

@section('content')
    @include('emails.partials.titulo', ['icone' => '💸', 'texto' => 'Segunda-feira: conta da Kicool'])

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:14px;">
        <tr><td style="padding:16px 18px;text-align:center;">
            <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#166534;">Pague à Kicool hoje</div>
            <div style="margin:4px 0 2px;font-size:32px;font-weight:800;color:#111827;">{{ $brl($aberto['pagar']) }}</div>
            <div style="font-size:13px;color:#4b5563;">só o que a plataforma já liberou (ou compra com prazo vencido)</div>
        </td></tr>
    </table>

    @php($somaDosDias = \App\Console\Commands\AvisarContaFornecedorSegunda::diasDaSoma($aberto['segunda'] ?? null))
    @if ($somaDosDias)
        <p style="margin:0 0 4px;font-size:13px;color:#4b5563;">Quanto entrou na soma em cada dia (dia em que a plataforma liberou):</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 0 16px;">
            @foreach ($somaDosDias as $dia)
                <tr><td style="{{ $td }}">{{ $dia }}</td></tr>
            @endforeach
        </table>
    @endif

    <p style="margin:0 0 6px;font-size:15px;color:#92400e;"><strong>Em espera: {{ $brl($aberto['espera']) }}</strong> — não pague; espere o produto voltar e devolva à Kicool.</p>
    @if ($aberto['espera_linhas'])
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 0 16px;background:#fffbeb;">
            @foreach ($aberto['espera_linhas'] as $l)
                <tr><td style="{{ $td }}">{{ $l['pedido'] ? '#'.$l['pedido'].' '.$l['canal_nome'] : ($l['descricao'] ?: 'sem pedido') }}<br><span style="color:#6b7280;">{{ $l['motivo'] }}</span></td><td style="{{ $td }}text-align:right;">{{ $brl($l['custo']) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if (($aberto['segunda']['adiantado']['valor'] ?? 0) > 0)
        <p style="margin:0 0 12px;font-size:14px;color:#075985;"><strong>Adiantado do C6: {{ $brl($aberto['segunda']['adiantado']['valor']) }}</strong> — já pago à Kicool; volta para o C6 quando a plataforma pagar
            ({{ collect($aberto['segunda']['adiantado']['canais'])->map(fn ($c) => $c['canal'].' '.$brl($c['valor']))->implode(' · ') }}).</p>
    @endif
    <p style="margin:0 0 16px;font-size:14px;color:#374151;">Esperando a plataforma pagar: <strong>{{ $brl($aberto['esperando']) }}</strong></p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 0 8px;">
        <tr><td style="{{ $td }}">Caiu das plataformas (pedidos verdes)</td><td style="{{ $td }}text-align:right;">{{ $brl($dep['caiu']) }}</td></tr>
        <tr><td style="{{ $td }}">− Kicool</td><td style="{{ $td }}text-align:right;">{{ $brl($dep['kicool']) }}</td></tr>
        @if (($dep['reembolso_c6'] ?? 0) > 0)
            <tr><td style="{{ $td }}">− Volta para o C6 (adiantado que a plataforma pagou)</td><td style="{{ $td }}text-align:right;">{{ $brl($dep['reembolso_c6']) }}</td></tr>
        @endif
        <tr><td style="{{ $td }}">− DAS {{ number_format(\App\Modules\Financeiro\Support\ContaDoFornecedor::aliquota(), 1, ',', '.') }}%</td><td style="{{ $td }}text-align:right;">{{ $brl($dep['imposto']) }}</td></tr>
        <tr><td style="{{ $td }}">− Zion ({{ $brl($dep['zion_fixo']) }} fixo da semana + {{ $brl($dep['zion_percentual']) }} de %)</td><td style="{{ $td }}text-align:right;">{{ $brl($dep['zion']) }}</td></tr>
        <tr><td style="{{ $td }}font-weight:800;">Transfira do C6 para a Cora</td><td style="{{ $td }}text-align:right;font-weight:800;color:{{ $dep['cora'] < 0 ? '#b91c1c' : '#166534' }};">{{ $brl($dep['cora']) }}</td></tr>
    </table>

    <p style="margin:16px 0 0;font-size:13px;"><a href="{{ rtrim((string) config('app.url'), '/') }}/admin/conta-fornecedor">Abrir a Conta do fornecedor no admin</a></p>
@endsection
