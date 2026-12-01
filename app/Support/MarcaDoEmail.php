<?php

namespace App\Support;

use App\Modules\Checkout\Models\Order;

/**
 * Marca dos e-mails ao comprador (pedido do Lira 2026-10-15: FerraKora
 * separado da KazaKora). Pedido feito no site FerraKora sai com o nome, o
 * logo (topo branco desde 14/11/2026) e o "Meus pedidos" do FerraKora; o
 * resto, com a KazaKora de sempre. Beauty Kora continua como KazaKora.
 *
 * `pedido` (2026-10-16, pedido do Lira): link para o cliente ver o detalhe
 * do pedido no site (área do cliente, /pedidos/{id}, pede login). No
 * FerraKora, que tem área própria, continua o "Meus pedidos" de lá.
 *
 * `rodape` e `whatsapp_link` (2026-10-28, pedido do Lira: e-mail da FerraKora
 * com tudo da FerraKora): nome do rodapé e WhatsApp de contato. Na FerraKora,
 * o mesmo número do site (src/lib/loja.js do ferrakora); na KazaKora, os de
 * config('loja.empresa').
 *
 * `cor` (2026-11-14, pedido do Lira: e-mail da FerraKora com o layout da
 * FerraKora): cor da faixa sob o logo, dos botões e dos links. Na FerraKora, o
 * índigo do site (#271E91, tailwind.config.js do ferrakora); na KazaKora, o
 * laranja de sempre.
 *
 * Beauty Kora (pedido do Lira 30/11/2026: "tá chegando tudo do BeautyKora com
 * logo e paleta da KazaKora"): nome, logo, rosa, site, WhatsApp e CNPJ da
 * Beauty Kora. O site ainda não tem área de pedidos, então o link do pedido
 * é o rastreio público (não pede login).
 */
class MarcaDoEmail
{
    /** @return array{nome: string, logo: string, fundo_topo: string, cor: string, site: string, meus_pedidos: string, pedido: string, rodape: string, whatsapp_link: string} */
    public static function doPedido(?Order $order): array
    {
        if ($order?->site_origem === Order::SITE_FERRAKORA) {
            return self::ferrakora();
        }

        if ($order?->site_origem === Order::SITE_BEAUTYKORA) {
            return self::beautykora($order);
        }

        return self::kazakora($order);
    }

    /** Também nos e-mails da conta FerraKora, que não têm pedido (nova senha). */
    /** @return array{nome: string, logo: string, fundo_topo: string, cor: string, site: string, meus_pedidos: string, pedido: string, rodape: string, whatsapp_link: string} */
    public static function ferrakora(): array
    {
        $site = rtrim((string) config('services.ferrakora.url'), '/');

        return [
            'nome' => 'FerraKora',
            // Logo novo da FerraKora (verde-limão e azul) sobre topo branco, como no topo do site (pedido do Lira
            // 14/11/2026: o e-mail ainda saía com o logo antigo). Arquivo novo: programa de e-mail guarda imagem pelo endereço.
            'logo' => url('/images/marca/ferrakora-email-v2.png'),
            'fundo_topo' => '#ffffff',
            'cor' => '#271E91',
            'site' => $site,
            'meus_pedidos' => $site.'/meus-pedidos',
            'pedido' => $site.'/meus-pedidos',
            'rodape' => 'FerraKora | Grupo AlphaKora',
            'whatsapp_link' => 'https://wa.me/5511927206026',
        ];
    }

    /** @return array{nome: string, logo: string, fundo_topo: string, cor: string, site: string, meus_pedidos: string, pedido: string, rodape: string, whatsapp_link: string, cnpj: string} */
    public static function beautykora(?Order $order = null): array
    {
        $site = rtrim((string) config('services.beautykora.url', 'https://beautykora.com'), '/');
        $rastreio = $order?->id ? route('rastreio.ver', $order->trackingRef()) : $site;

        return [
            'nome' => 'Beauty Kora',
            // Logo do topo do site (ícone + BEAUTY KORA em rosa), em PNG para o programa de e-mail.
            'logo' => url('/images/marca/beautykora-email.png'),
            'fundo_topo' => '#ffffff',
            'cor' => '#c2416b',
            'site' => $site,
            'meus_pedidos' => $rastreio,
            'pedido' => $rastreio,
            'rodape' => 'Beauty Kora',
            'whatsapp_link' => 'https://wa.me/5511920424955',
            'cnpj' => '65.604.590/0001-07',
        ];
    }

    /** @return array{nome: string, logo: string, fundo_topo: string, cor: string, site: string, meus_pedidos: string, pedido: string, rodape: string, whatsapp_link: string} */
    public static function kazakora(?Order $order = null): array
    {
        return [
            'nome' => 'KazaKora',
            'logo' => Marca::urlAbsoluta('logo_nav'),
            'fundo_topo' => '#ffffff',
            'cor' => '#f27a2a',
            'site' => url('/'),
            'meus_pedidos' => route('pedidos.meus'),
            'pedido' => $order?->id ? route('pedidos.ver', $order->id) : route('pedidos.meus'),
            'rodape' => (string) config('loja.empresa.nome'),
            'whatsapp_link' => (string) config('loja.empresa.whatsapp_link'),
        ];
    }
}
