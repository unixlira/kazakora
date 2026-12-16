@extends('emails.layout')

@section('title', 'Falta o endereço de entrega')
@section('preheader', 'Seu pagamento foi aprovado. Informe nome, WhatsApp e endereço para o pedido '.$order->numero.' ser preparado e enviado.')

@section('content')
    @php
        $marca = $marcaEmail ?? \App\Support\MarcaDoEmail::kazakora($order);
        $cor = $marca['cor'];
        $rotulo = 'font-family: Arial, Helvetica, sans-serif; font-size: 12px; line-height: 16px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: #6b7280;';
    @endphp

    @include('emails.partials.status-pedido', ['numero' => $order->numero, 'titulo' => 'Pagamento aprovado! Falta o endereço.', 'cor' => $cor, 'passo' => 1])

    <p style="margin: 0 0 16px; font-size: 15px; line-height: 23px; color: #374151;">
        Recebemos o pagamento do pedido <strong style="color: {{ $cor }};">{{ $order->numero }}</strong>.
        Para a gente emitir a nota fiscal e enviar, falta só você informar <strong>nome, WhatsApp e endereço de entrega</strong>.
        Leva menos de 1 minuto.
    </p>

    @include('emails.partials.botao', ['url' => $link, 'texto' => 'Informar meus dados de entrega', 'cor' => '#0FB930', 'largo' => true])

    <p style="margin: 18px 0 8px; font-size: 14px; line-height: 21px; color: #374151;">
        Teve alguma dificuldade? Nosso suporte no WhatsApp ajuda você a concluir.
    </p>
    @include('emails.partials.botao', ['url' => $suporte, 'texto' => 'Falar com o suporte no WhatsApp', 'cor' => '#25D366', 'largo' => true])

    @if ($order->items->isNotEmpty())
        <div style="{{ $rotulo }} margin: 18px 0 2px;">Resumo do pedido</div>
        @include('emails.partials.itens-do-pedido', ['order' => $order])
        @include('emails.partials.resumo-valores', ['order' => $order])
    @endif

    <p style="margin: 24px 0 0; font-size: 12px; line-height: 18px; color: #9ca3af;">
        O pedido só é preparado e enviado depois que você informar nome, contato e endereço completos. Se já informou, pode ignorar este e-mail.
    </p>
@endsection
