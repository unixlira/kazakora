# Checkout "pagamento primeiro" (V2 experimental)

Pedido do Lira em 15/12/2026: um checkout em que o cliente escolhe como paga
logo de cara ("dá sensação de checkout rápido") e informa os dados de entrega
**depois** do pagamento aprovado. Fica ao lado do checkout atual, sem
substituí-lo.

## Fluxo

Linha do tempo pequena no topo, com dois passos: **1. Pagamento** e
**2. Seus dados e entrega** (verde suave `#00843f`, fundo `emerald-50`, cinza no
pendente; ✓ no passo 1 depois de pagar). Componente:
`resources/js/Modules/Checkout/Partes/PassosPagamentoPrimeiro.vue`.

1. **Pagamento** (`Checkout/PagamentoPrimeiro.vue`): resumo do pedido, Pix ou
   Cartão, "Leve junto" (order bump) e cupom.
   - Pix: só e-mail ("para enviar o comprovante") e CPF. Logado com CPF válido
     no cadastro: nada a digitar.
   - Cartão: Brick do Mercado Pago (número, nome no cartão, validade, CVV, CPF do
     titular, parcelas) + e-mail. O CPF do titular vai como documento do
     comprador (`buyer_document`) e o nome do cartão (quando o Brick entrega)
     pré-preenche o passo 2.
   - Cartão recusado: o modal mostra o motivo e o "Tentar de novo" volta para a
     mesma tela, onde dá para trocar para o Pix.
   - Linha pequena: "Depois do pagamento, você informa os dados de entrega (leva
     menos de 1 minuto)." e o link discreto "Prefere preencher os dados
     primeiro?" para o checkout atual (`/finalizacao?dados_primeiro=1`).
2. **Seus dados e entrega** (`Checkout/PagamentoPrimeiroDados.vue`), só com o
   pagamento aprovado: nome (pré-preenchido com o do cartão), WhatsApp, e-mail
   (pré-preenchido), CEP (autocompleta) + número/complemento. Aviso no topo:
   "Necessário para finalizar seu pedido: sem estes dados não conseguimos emitir
   a nota fiscal nem enviar." Um botão "Confirmar entrega", que só habilita com
   tudo preenchido. Depois vai para "Pedido confirmado".

## Onde abre

- `https://kazakora.com/finalizacao/v2` (redireciona para
  `https://seguro.kazakora.com/pagamento/v2` quando o checkout seguro está
  ligado, como o `/finalizacao` atual).
- Rotas: `finalizacao.v2` (GET), `finalizacao.v2.pagamento` (POST),
  `finalizacao.v2.dados` / `finalizacao.v2.dados.salvar` (GET/POST
  `/finalizacao/v2/{order}/dados`), `pagamento.seguro.v2`.
- O link do passo 2 vale para o dono logado, para o convidado na mesma sessão e
  pelo link assinado (30 dias) dos lembretes.

## Teste A/B

`CHECKOUT_V2_PERCENTUAL` (0 a 100, padrão **0** = desligado). Com valor > 0,
quem abre `/finalizacao` é sorteado uma vez (cookie `kazakora_checkout_ab`, 30
dias) e o grupo V2 vai para a V2. A variante é gravada em
`orders.checkout_variante`, `leads.checkout_variante` e
`lead_checkout.checkout_variante`:

- `atual`: checkout de sempre;
- `pagamento_primeiro`: V2;
- `pagamento_primeiro_trocou`: caiu na V2 e clicou em "Prefere preencher os
  dados primeiro?".

Comparar conversão por variante com `checkout_variante` nos pedidos pagos e nos
leads.

## Preço e frete

- Sem CEP, o preço é o da página do produto (frete embutido do destino da
  navegação) e a entrega é a grátis padrão. **Sem TURBO/Entrega Expressa na
  V2.**
- Quando o CEP real chega e daria outro valor, a loja absorve a diferença e
  grava em `orders.diferenca_frete_absorvida` (positivo = a loja deixou de
  cobrar).
- Preço, bump, cupom, desconto Pix e parcelas são sempre recalculados no
  servidor (`CheckoutController::processarPagamento`, o mesmo do checkout
  atual). O total vindo da tela é ignorado.

## Pedido pago aguardando dados

O pedido nasce com `aguardando_dados_entrega_desde` preenchido e campos de
entrega vazios. Enquanto isso **nada sai**:

| Elo | Trava |
| --- | --- |
| NF-e | `GenerateInvoiceJob` sai sem emitir; `RetryStuckInvoices`, `AlertarNotaEEtiquetaPendentes` e `ConciliacaoFiscalService::vendasSemNota` ignoram |
| Etiqueta / envio | `ConfirmChannelShippingJob` sai; `ChannelShippingService::confirm`, `LojaShippingDriver::confirmShipping` e `MelhorEnvioAutoShipping::confirm` recusam |
| Melhor Envio / J3 | `MelhorEnvioAutoShipping::escolherNoPedido` não escolhe; `CotarFreteDoPedidoJob` não é disparado |
| KoraSync | fila do `DashboardAgentController::queue` só mostra pedidos com dados |
| WhatsApp "pedido aprovado" da loja | adiado |

Escopo para consultas novas: `Order::comDadosDeEntrega()`.

Quando o cliente confirma (`CompletarDadosDeEntrega::completar`): grava o
endereço na conta e no pedido, tira a marca, registra
`dados_entrega_completos_em`, libera a expedição
(`OrderPaymentFinalizer::liberarExpedicao`: nota + WhatsApp da loja), cota o
frete, manda as boas-vindas da conta nova e resolve o alerta do sino. Duplo
envio não libera de novo.

## Lembretes e suporte

`php artisan checkout:lembrar-dados-entrega` (a cada 5 minutos no agendador)
manda e-mail + WhatsApp aos **15 min, 2 h e 24 h** depois do pagamento, com o
link assinado para completar e o botão "Falar com o suporte no WhatsApp"
(número da loja, mensagem pronta com o nº do pedido; a Manuela inicia o
atendimento, o desfecho é humano). Também acende o alerta
`pedido_sem_dados_entrega` no sino do painel. `--simular` mostra sem enviar.

**Não há estorno nem cancelamento automático** (decisão do Lira, 15/12/2026).
Pedido parado é tratado pela equipe.

WhatsApp: modelo genérico da Meta em `WHATSAPP_TEMPLATE_COMPLETAR_ENTREGA`
(idioma em `WHATSAPP_TEMPLATE_COMPLETAR_ENTREGA_IDIOMA`, padrão `pt_BR`).
Corpo com `{{1}}` = primeiro nome e `{{2}}` = nº do pedido; botão de URL
dinâmica com base `https://kazakora.com/finalizacao/v2/{{1}}` (o comando manda
o sufixo do link assinado). Sem o modelo aprovado, ou sem telefone (comum no
Pix de quem não tem conta), só o e-mail sai.

## Dados e LGPD

- E-mail e CPF digitados vão para o lead na hora (`/finalizacao/lead-campo`),
  como no checkout atual.
- Antifraude do Mercado Pago: e-mail, CPF, nome do titular, IP e device id
  (`MP_DEVICE_SESSION_ID`).
- Conta de convidado criada no pagamento com nome provisório
  ("Cliente KazaKora", nunca mandado ao Mercado Pago como nome); o nome real
  entra no passo 2.
- Termos, Política de Entrega e Política de Privacidade têm o parágrafo do
  pagamento primeiro; o cookie `kazakora_checkout_ab` está na Política de
  Cookies e em `docs/privacidade-e-cookies.md`.

## Migration

`2026_12_15_230000_checkout_pagamento_primeiro`: em `orders`,
`checkout_variante`, `aguardando_dados_entrega_desde` (índice),
`dados_entrega_completos_em`, `lembretes_dados_entrega`,
`ultimo_lembrete_dados_em`, `diferenca_frete_absorvida`,
`conta_nova_pagamento_primeiro`; em `leads` e `lead_checkout`,
`checkout_variante`. Só colunas novas, todas opcionais.

## Testes

`tests/Feature/Checkout/CheckoutPagamentoPrimeiroTest.php`.
