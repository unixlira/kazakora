@extends('emails.layout')

@php
    $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
    $canais = ['tiktok_shop' => 'TikTok Shop', 'mercado_livre' => 'Mercado Livre', 'shopee' => 'Shopee', 'amazon' => 'Amazon', 'loja' => 'Site KazaKora'];
    $onde = ['tiktok_shop' => 'conta bancária', 'mercado_livre' => 'conta Mercado Pago', 'shopee' => 'carteira Shopee', 'amazon' => 'conta bancária', 'loja' => 'Mercado Pago'];
    $grupos = $pagos->groupBy(fn ($c) => $c->canal.'|'.$c->repasse_em->toDateString().'|'.$c->vendido_em?->toDateString())
        ->sortKeys();
    $td = 'padding:7px 8px;border-bottom:1px solid #e5e7eb;font-size:13px;vertical-align:top;color:#111827;';
    $th = 'padding:7px 8px;background:#f3f4f6;font-size:12px;text-align:left;color:#374151;';
@endphp

@section('title', 'Pagamento ao fornecedor')
@section('preheader', $pagos->isNotEmpty() ? 'Pagar '.$brl($pagos->sum('custo')).' ao fornecedor: a plataforma já depositou '.$pagos->count().' pedidos' : 'Conferência dos repasses')

@section('content')
    @include('emails.partials.titulo', ['icone' => '💸', 'texto' => 'Pagamento ao fornecedor'])

    @if ($pagos->isEmpty())
        <p style="margin:0 0 18px;font-size:15px;color:#111827;"><strong>Nada a pagar hoje.</strong> Nenhuma plataforma depositou venda dos pedidos retirados desde o último e-mail.</p>
    @else
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:14px;">
            <tr><td style="padding:16px 18px;text-align:center;">
                <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#166534;">Pagar ao fornecedor agora</div>
                <div style="margin:4px 0 2px;font-size:32px;font-weight:800;color:#111827;">{{ $brl($pagos->sum('custo')) }}</div>
                <div style="font-size:13px;color:#4b5563;">As plataformas já depositaram {{ $brl($pagos->sum('repasse_valor')) }} de {{ $pagos->count() }} {{ $pagos->count() === 1 ? 'pedido' : 'pedidos' }}</div>
            </td></tr>
        </table>

        @foreach ($grupos as $chave => $grupo)
            @php([$canal, $dia, $venda] = explode('|', $chave))
            <p style="margin:16px 0 6px;font-size:15px;color:#111827;">
                <strong>{{ $canais[$canal] ?? $canal }}</strong> pagou em {{ \Illuminate\Support\Carbon::parse($dia)->format('d/m') }}
                <strong>{{ $brl($grupo->sum('repasse_valor')) }}</strong> ({{ $onde[$canal] ?? '' }})
                referente a {{ $grupo->count() }} {{ $grupo->count() === 1 ? 'pedido vendido' : 'pedidos vendidos' }} em {{ $venda ? \Illuminate\Support\Carbon::parse($venda)->format('d/m') : '—' }}
                → <strong>pagar {{ $brl($grupo->sum('custo')) }}</strong>
            </p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                <tr><th style="{{ $th }}">Pedido</th><th style="{{ $th }}">Produtos</th><th style="{{ $th }}">Caiu</th><th style="{{ $th }}">Pagar</th></tr>
                @foreach ($grupo->sortBy('order_id') as $conta)
                    <tr>
                        <td style="{{ $td }}">#{{ $conta->order_id }}<br><span style="font-size:11px;color:#6b7280;">{{ $conta->external_order_id }}</span></td>
                        <td style="{{ $td }}">@foreach ($conta->itens as $item){{ $item['qtd'] }}× {{ \Illuminate\Support\Str::limit($item['nome'], 50) }}<br>@endforeach</td>
                        <td style="{{ $td }}">{{ $brl($conta->repasse_valor) }}</td>
                        <td style="{{ $td }}"><strong>{{ $brl($conta->custo) }}</strong></td>
                    </tr>
                @endforeach
            </table>
        @endforeach
    @endif

    @if ($cancelados->isNotEmpty())
        <p style="margin:22px 0 6px;font-size:15px;color:#991b1b;"><strong>Cancelados: não pagar, devolver o produto ao fornecedor</strong></p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
            @foreach ($cancelados as $conta)
                <tr><td style="{{ $td }}">#{{ $conta->order_id }} · {{ $canais[$conta->canal] ?? $conta->canal }}</td>
                    <td style="{{ $td }}">@foreach ($conta->itens as $item){{ $item['qtd'] }}× {{ \Illuminate\Support\Str::limit($item['nome'], 50) }}<br>@endforeach</td>
                    <td style="{{ $td }}">{{ $brl($conta->custo) }}</td></tr>
            @endforeach
        </table>
    @endif

    <p style="margin:22px 0 6px;font-size:15px;color:#111827;"><strong>Ainda esperando a plataforma pagar</strong></p>
    @if ($aguardando->isEmpty())
        <p style="margin:0;font-size:13px;color:#4b5563;">Nenhum pedido. Tudo o que foi retirado já foi depositado.</p>
    @else
        <p style="margin:0 0 6px;font-size:13px;color:#4b5563;">{{ $aguardando->count() }} pedidos · {{ $brl($aguardando->sum('custo')) }} ao fornecedor</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
            <tr><th style="{{ $th }}">Canal</th><th style="{{ $th }}">Vendidos em</th><th style="{{ $th }}">Pedidos</th><th style="{{ $th }}">Fornecedor</th></tr>
            @foreach ($aguardando->groupBy(fn ($c) => $c->canal.'|'.$c->vendido_em?->toDateString())->sortKeys() as $chave => $grupo)
                @php([$canal, $venda] = explode('|', $chave))
                <tr><td style="{{ $td }}">{{ $canais[$canal] ?? $canal }}</td>
                    <td style="{{ $td }}">{{ $venda ? \Illuminate\Support\Carbon::parse($venda)->format('d/m') : '—' }}</td>
                    <td style="{{ $td }}">{{ $grupo->count() }}</td>
                    <td style="{{ $td }}">{{ $brl($grupo->sum('custo')) }}</td></tr>
            @endforeach
        </table>
    @endif

    @foreach ($falhas as $falha)
        <p style="margin:16px 0 0;font-size:12px;color:#b45309;">Não consegui conferir agora: {{ $falha }}. Tento de novo amanhã.</p>
    @endforeach

    <p style="margin:20px 0 0;font-size:12px;color:#6b7280;">Conferido pelo número de cada venda: demonstrativo do TikTok, liberação do Mercado Pago, carteira da Shopee e liquidação da Amazon. Valor a pagar = preço de custo de cada produto no dia da retirada.</p>
@endsection
