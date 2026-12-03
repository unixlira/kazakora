# Mapa de custos e lucro — KazaKora

Criado em 10/10/2026. **Uma conta só** para lucro em todo o sistema:
`App\Modules\Marketplace\Support\ContributionMargin::periodo()`. Painel
financeiro, KoraSync e o e-mail "Resultado do dia" usam ela. Tela ou relatório
novo que mostre lucro **tem que usar essa classe**, nunca refazer a conta.

```
lucro líquido = receita
              − custo dos produtos
              − taxas dos canais
              − frete pago pela loja (Correios, Melhor Envio, Flex)
              − insumos (tela Insumos)   ← R$ por pedido fora desde 02/12/2026
              − anúncios (consumo)
              − imposto (Simples Nacional)      ← em todas as telas desde 18/10/2026
```

## Cada linha, de onde vem

| Linha | Fonte | Observação |
|---|---|---|
| Receita | `orders.subtotal` dos pedidos pagos/enviados/entregues, sem notas de devolução | **Frete do comprador fica fora** (Shopee/ML/TikTok: ele paga direto à logística do canal). **Exceção Amazon:** a loja envia pelos próprios Correios e o frete do comprador vem no repasse — é receita. **Site (2026-10-12):** subtotal − `discount_amount` (cupom, Pix e desconto da plataforma do frete embutido são da própria loja); o frete embutido no preço é receita e o custo dos Correios sai na linha de frete. |
| Custo dos produtos | `products.cost_price × quantidade`; item sem produto: `order_items.manual_cost_price` (já é o **total da linha**, não multiplicar) | Produto sem custo cadastrado conta como custo zero → lucro inflado. Conferir em Financeiro. |
| Taxas dos canais | `order_channel_fees` (por pedido) | `source`: `api` (real, ML/Shopee), `report`/`tiktok_income_settlement` (extrato real), **`estimate`** (TikTok antes do extrato — provisão), `manual`. |
| Frete pago pela loja | Correios (`correios_pre_postagens.postage_price`) + Flex (entregas × custo por entrega) | `orders.shipping_cost` **não é custo** — é o frete do comprador (fica só informativo). |
| Anúncios | `channel_ad_spends.spend` (consumo **diário** por canal) | Ver armadilhas abaixo. |
| Imposto | receita × `LOJA_SIMPLES_ALIQUOTA` (4,5%) desde `LOJA_SIMPLES_DESDE` | Estimativa do DAS; o oficial é a guia. Vence dia 20 do mês seguinte. Empresa no **Simples Nacional** desde 01/09/2026 (antes MEI). |

## Armadilhas dos anúncios (ADS)

**Gasto total com ADS ≠ gasto nos anúncios do período.** Três coisas diferentes,
que **nunca** podem ser somadas entre si:

1. **Recarga de carteira** (`ads_recharges`, tela Recargas de Anúncio) — dinheiro
   que saiu da conta e foi para o saldo de anúncios da Shopee/ML. É **movimento de
   caixa**, não custo: o custo é quando o saldo é consumido. **Nunca entra no lucro.**
   Somar recarga + consumo conta o mesmo dinheiro duas vezes.
2. **Consumo diário** (`channel_ad_spends`, `php artisan ads:sync-spend`, todo dia
   06:00, janela de 3 dias porque a Shopee ajusta o dia anterior) — **este é o
   custo** que entra no lucro. Hoje: **Shopee Ads e Mercado Ads**.
3. **Anúncio descontado na liquidação** (TikTok GMV Max: `marketplace_settlement_details.gmv_max_ad_fee`)
   — vem dentro do extrato do canal, junto das taxas. Se um dia o TikTok Ads for
   lançado também em `channel_ad_spends`, o GMV Max **não** pode ser contado de novo.

**Buracos conhecidos (10/10/2026):**
- ~~TikTok Ads não é registrado em lugar nenhum~~ **Resolvido (18/10/2026):** o GMV Max
  vem no extrato como linha própria "Pagamento de GMV para anúncios do TikTok" (sem
  pedido) e entra no ADS do TikTok pela data do demonstrativo
  (`ContributionMargin::adsDoExtrato`). A coluna `gmv_max_ad_fee` do pedido continua
  zerada e não é somada.
- **Amazon Ads** idem (sem integração).

## Valor da nota fiscal = valor que o cliente pagou (regra fixa, 11/10/2026)

Decisão do Lira: **toda NF-e de venda sai pelo valor que o cliente pagou**,
não pelo preço cheio do anúncio. Cupom e subsídio das plataformas (TikTok,
Shopee, Mercado Livre, Amazon — todas dão cupom próprio às vezes) abatem o
valor da nota, e com isso o imposto do Simples.

- No Bling (notas do TikTok/Amazon), o pedido chega com os itens pelo preço
  cheio e as parcelas pelo valor pago. `BlingInvoiceImporter::alinharNotaAoCadastro()`
  reparte o pago entre os itens (proporcional ao preço cheio) antes de enviar;
  sem isso o Bling recusa ("total das parcelas difere do total da nota").
- Pedido de R$ 0 (amostra/brinde) não vira nota de venda.

## Buracos de valor conhecidos (10/10/2026)

- **Comissão da Amazon:** o Bling devolve `taxaComissao = 0` nos pedidos da Amazon
  (ele não recebe a comissão). 36 de 37 pedidos sem taxa → lucro da Amazon inflado
  (~12–15% da venda). Fonte real: relatório de pagamentos da Amazon (Seller Central)
  ou SP-API Finances (conta SP-API desconectada desde 12/08).
  **Resolvido (17/10/2026):** a taxa real vem da SP-API, Finances API 2024-06-19
  (`php artisan amazon:taxas-reais --dias=30`, de hora em hora aos 35 min;
  `--seco` só simula). Grava como o relatório (`source = report`, linha em
  `marketplace_settlement_details` com `source_file = sp-api:finances/2024-06-19`):
  taxa = produto + frete do cliente − líquido. Lançamento diferido e liberado
  contam uma vez; reembolso não muda a taxa (a venda sai pelo `estornado_em`);
  taxa manual não é sobrescrita. A coleta pela tela da Seller Central na Cora Box
  foi desligada. Detalhes em `TaxasAmazonSpApi`.
- **TikTok:** taxa da maioria dos pedidos desde setembro é **estimada**
  (`orders:estimar-taxas-tiktok`); último extrato real importado vai até 21/09.
  Valor real só com o extrato (Income) do TikTok Seller Center.
- **Itens vendidos sem custo do produto:** 27 (conferir em Financeiro).

## Conferências feitas na migração para a produção (10/10/2026)

Pedidos no banco × fonte, mês a mês: **nenhum faltando** — ML (API, mai–out),
Shopee (API, jul–out; os não pagos ficam de fora de propósito), TikTok e Amazon
(Bling, jun–out).

## Auditoria de 2026-10-11: uma conta só

- **Conta oficial:** `ContributionMargin::periodo()` e `porCanal()`. O painel, o KoraSync, o e-mail diário e o Financeiro usam as duas. O Financeiro não faz mais conta própria.
- **Venda efetiva** (`Order::vendaEfetiva()`) é o que conta como receita. Ficam de fora:
  - notas de devolução;
  - nota avulsa, porque até hoje toda avulsa foi nota reemitida de uma venda que já existe no ML ou no TikTok e contava em dobro;
  - pedido estornado por inteiro (`orders.estornado_em`).
- **Mercado Pago:** o comando `mercadopago:conciliar` roda todo dia às 05:40 e cobre os últimos 60 dias. Ele baixa todos os pagamentos da conta e separa:
  - **site:** pelo número da transação em `payments.mercadopago_payment_id`;
  - **Mercado Livre:** pelo `order.type = mercadolibre`;
  - **bônus do Flex:** pelas transferências `bonificaciones_flex`.
- **Taxa real** (`source = report`):
  - ML: receita − líquido recebido, incluindo comissão e frete cobrado do vendedor;
  - site: taxa do Mercado Pago;
  - essa taxa nunca é sobrescrita pela API nem pelo Bling.
- **Bônus do Flex:** entra somando na margem (`bonificacoes`).
- **Imposto (Simples):** a base é o valor da NF-e de venda autorizada. Se o pedido ainda não tem nota importada, usa a receita.

## Validação de 2026-10-18

- **Imposto na conta oficial:** `ContributionMargin::periodo()`/`porCanal()` devolvem
  `imposto` e `lucro` (= `margem` − imposto). O card do painel ("Lucro líquido do mês"),
  o Financeiro (topo, por canal e "Como o lucro é calculado"), o KoraSync
  (`net_profit_today`) e o e-mail das 23h50 mostram o `lucro`. `margem` continua
  existindo (antes do imposto) para Indicadores e alertas.
- **Extrato do TikTok em dobro:** o TikTok dá ID provisório ao demonstrativo
  "Pagamento pendente" e troca pelo definitivo quando paga; como o ID entra na chave
  única, o mesmo pedido era gravado de novo a cada download (116 pedidos de ago a
  out/2026: receita e taxa em dobro, margem do TikTok inflada em R$ 2.035 em agosto,
  R$ 1.153 em setembro e R$ 1.044 em outubro). O importador agora remove a linha
  superada (`ImportadorDemonstrativoTikTok::removerLinhasSuperadas`) e
  `php artisan tiktok:limpar-extrato [--seco]` limpa o que já entrou (cópia em
  `storage/app/private/backups/`) e refaz a taxa real.
- **Taxa estimada do TikTok** (pedido sem extrato) é conservadora: nos pedidos já
  liquidados de ago a out/2026 ela previu de 7% a 25% MENOS de repasse do que o real.
  Não foi mudada; some quando o extrato chega.
- **Notas de devolução** sem estorno no Mercado Pago (12 vendas de ago/set): o
  dinheiro ficou na conta, então a venda continua na receita. O DAS oficial abate
  devoluções; a estimativa daqui não abate (fica um pouco maior que a guia).
- **Reembolso de logística/da plataforma do TikTok** (R$ 560 em set, R$ 291 em out):
  dinheiro que entra por pedido perdido/cancelado; não entra no lucro (conservador).

## Correções de 2026-10-31 (auditoria do financeiro)

- **Meta Ads na conta:** `ads:sync-spend` grava o gasto diário com canal `meta_ads`; `porCanal()` junta no canal `loja`. A tela da Meta continua lendo a API.
- **ADS:** janela de 7 dias e rodada extra às 23:30, antes do e-mail das 23:50.
- **Extrato do TikTok:** regra 3 de `removerLinhasSuperadas` tira a linha "Pagos" repetida com ID provisório e definitivo; a regra 2 olha `updated_at`, para não apagar GMV Max real do mesmo arquivo.
- **Cobranças sem pedido na linha de taxas** (`ContributionMargin::cobrancasSemPedido`): Full e Minha página do ML e DIFAL da Shopee (`financeiro:lancamentos`, tabela `financeiro_lancamentos`), reembolso e cobrança de pedido cancelado do TikTok, frete recebido no Mercado Pago, etiqueta de pedido fora da receita.
- **Ao levar à produção, dados a acertar uma vez:** `tiktok:limpar-extrato`, reimportar o último demonstrativo do TikTok, `ads:sync-spend --dias=60`, `financeiro:lancamentos --desde=2026-05-01`, `orders:recalcular-taxas --desde=2026-07-01 --canal=shopee`.
- **Fora daqui:** custo sem histórico, imposto real da guia DAS (insumos entraram em 12/11/2026, abaixo).

## Lacunas fechadas em 12/11/2026 (pedido do Lira)

- **Insumos** (linha nova `insumos`, entra na margem): `insumos_embalagem` = `LOJA_INSUMOS_POR_PEDIDO` (R$ 2,00) × pedidos de venda efetiva que a loja embala (Full do ML fica de fora: `channel_shipments.shipping_method = fulfillment`); `insumos_lancados` = tela **Financeiro › Insumos** (`insumos_lancamentos`, só admin), pela data do lançamento. Em `porCanal()` os lançamentos são rateados pelos pedidos embalados do período (sem pedido, tudo no `loja`), então `periodo()` continua igual à soma dos canais. Em `porItem()` ficam em `canal.insumos_lancados`, como o ADS.
- **Frete do Melhor Envio:** `correios()` soma também `melhor_envio_envios.preco` das etiquetas `paga`/`gerada` não canceladas, no mês da venda; o TURBO é abatido também de pedido com etiqueta ME; etiqueta ME de pedido fora da venda vai para `cobrancasSemPedido`.
- **Devolução concluída sai da venda** (`semDevolucao()` e `Order::vendaEfetiva()`): caso `devolucao` com produto de volta (situação conferida/entregue ou `return_status = delivered`, salvo veredito "não recebemos") ou NF-e de devolução de venda autorizada referenciando a chave da nota do pedido. Simplificação: vale para o pedido inteiro; a taxa do canal sai junto (Shopee/ML devolvem a comissão no reembolso total); o frete pago pela loja continua custo (via `cobrancasSemPedido`).
- **Meta da FerraKora:** `ads:sync-spend` grava a conta `FERRAKORA_META_ADS_AD_ACCOUNT_ID` (config `services.meta_ads.ferrakora_ad_account_id`) com canal `ferrakora`, que é o canal dos pedidos da FerraKora no `porCanal()`.
- **Custo do produto pela compra real (tela Financeiro › Compras, só admin):** reaproveita `purchase_orders`/`purchase_order_items` com `origem = compra`. Custo efetivo por unidade = valor pago + frete e outros custos da compra rateados pelo valor de cada item (`CustoDaCompra::ratear`). `products.cost_price` só muda pelo botão "Atualizar custo do produto" (item pai leva o custo às variações); o item guarda custo anterior, quando e quem aplicou. Entrada no estoque é opcional (desligada por padrão, usa o `StockManager` do "Receber" dos pedidos de compra). XML da NF-e de compra pré-preenche fornecedor (CNPJ/nome) e itens (GTIN, SKU = cProd, nome).

## Lucro por pedido dos sites (25/11/2026)

Card "Últimos pedidos dos sites" no Resultado do painel de E-commerces
(`LucroPorPedido`, só com `financeiro.view`). Mesmas peças da `ContributionMargin`,
olhando um pedido: receita (`receitaSql`) − produto (`custoSql`) − frete
(Correios + Melhor Envio pago − TURBO) − taxa (`order_channel_fees`; sem linha,
estimada: Pix 0,99%, cartão 4,98%, boleto R$ 3,49 — `config/ofertas.php`) −
imposto (alíquota × nota, ou receita) − insumos (R$ por pedido + parte dos
lançamentos da tela Insumos) − anúncio do dia da loja (`channel_ad_spends`,
Meta da KazaKora como `loja`) ÷ pedidos pagos da loja no dia.

Soma dos pedidos × painel: igual, exceto (1) taxa estimada, que o painel só conta
quando a linha existe; (2) anúncio de dia sem pedido pago, que não cai em pedido;
(3) `cobrancasSemPedido` (etiqueta de pedido cancelado); (4) centavos de
arredondamento do imposto.

## Oferta Relâmpago com 22% de lucro líquido (27/11/2026)

Botão "Preço com 22% de lucro" em Marketing › Ofertas Relâmpago. Conta em
`App\Modules\Catalog\Support\LucroDaRelampago`, com as peças da `ContributionMargin`:

```
venda  = preço do anúncio na oferta + frete embutido (ofertas.frete_estimado, R$ 25)
lucro  = venda × (1 − imposto − taxa do pagamento no pior caso entre cartão e Pix)
         − custo − frete pago (R$ 25) − insumos (insumosPorPedido)
margem = lucro ÷ venda  ≥ 22%
```

Desconto arredondado para baixo no centésimo de % (o preço nunca fica abaixo do da conta).
Sem custo cadastrado ou sem espaço para desconto, o botão avisa e não aplica.

## "Compre 1, o 2º sai por R$ X" (27/11/2026)

Cupom do dia `LEVE2` + DDMM (ex. `LEVE22811`), criado por `php artisan loja:cupom-leve2`
(meia-noite de São Paulo e de hora em hora, sem reativar o que foi desligado à mão),
só na KazaKora. Conta em `App\Modules\Checkout\Support\LeveDois`, config `config/leve_dois.php`.

```
X = (custo + frete incremental + R$ 20) ÷ fatia do pior caso
fatia = min(1 − cartão 4,98%, (1 − Pix do produto) × (1 − taxa Pix 0,99%)) − imposto (aliquotaSimples)
frete incremental = ofertas.frete_estimado (R$ 25) × kg tarifável começado (mín. 1 kg)
X arredondado para cima em ,90 ou ,99; fora se X >= preço de cadastro (sem frete) ou sem custo
```

- Insumos e anúncio não entram (mesma caixa, mesmo clique).
- No checkout cada par (2ª, 4ª…) sai por X; não acumula com Oferta do Dia/Relâmpago nem com
  desconto de kit. A caixa única desses itens sai do cupom (o X já paga o frete da 2ª), então o
  par custa exatamente "1 unidade + X". O Pix desses pedidos vale sobre o que sobra depois do cupom.
- Registro: `orders.coupon_code` e, por item, `order_items.leve2_unidades`, `leve2_preco_normal`,
  `leve2_preco`, `leve2_desconto` (soma = desconto do cupom no pedido).
- JSON público para os posts: `GET /api/promocao-do-dia`.

## Revisão do painel de Faturamento (02/12/2026, precificação da Zaio)

A Zaio (Paolla) precifica com: custo do produto **com insumos**, imposto 4,5%,
comissão Zaio 2%, 10% para ADS + afiliados, taxas dos canais e frete. Nenhum
custo fixo entra no preço. A conta oficial foi conferida contra isso:

- **R$ 2,00 de embalagem por pedido saiu do lucro** (`insumos_embalagem` fica
  sempre 0). Era duplicidade: o custo cadastrado já tem os insumos.
  `insumosPorPedido()` continua só nas calculadoras de preço (Relâmpago, CPA,
  régua), que não foram mexidas.
- **Taxa, frete e afiliado do canal saem uma vez**, pelo repasse real:
  Shopee `venda − escrow`, ML `venda − líquido do Mercado Pago`, TikTok
  `vendas líquidas − liquidado` do demonstrativo (afiliado e frete dentro),
  Amazon pela SP-API. Nenhum deles é descontado de novo em outra linha.
- **ADS = gasto real** (`channel_ad_spends` + GMV Max do extrato). Os 10% da
  precificação são previsão e não entram.
- **Imposto 4,5% uma vez**, sobre a nota (sem nota, a receita).
- **Comissão da Zaio (2%) não entra** na conta: foi testada em 27/11 (#1795) e
  revertida. Se ela é cobrada de fato, é custo real que falta; decisão do Lira.
- O lucro mostrado é **antes dos custos fixos** (aluguel, salários, sistemas).

## Auditoria dos painéis Marketplaces x E-commerces (02/12/2026)

Conferido contra o banco de produção, número a número, por conta
independente (Resultado, Indicadores, Mês a mês e Resultado e margem).
Correções:

- **Cartão do site sem taxa:** o checkout guarda o número da ORDEM do
  Mercado Pago (`PAY01...`) e não o do pagamento, então a conciliação não
  achava o pagamento de cartão e ele ficava em `outro`, sem taxa. Agora o
  pagamento também é achado pela referência externa `order-{pedido}-...`
  (só pedido do site, `origin = loja`), e a taxa real (cobrado − líquido)
  entra na próxima conciliação.
- **Taxa do site ainda não conciliada:** `ContributionMargin::taxasEstimadasDoSite()`
  estima pelo meio do pagamento APROVADO (Pix 0,99%, cartão 4,98%, boleto
  R$ 3,49), em `periodo()`, `porCanal()`, `porItem()` e `qualidadeTaxas()`
  (como "estimada"). O card "Últimos pedidos dos sites" usa a mesma regra,
  então os dois batem. Pedido sem pagamento aprovado não tem taxa.
- **Frete cobrado do cliente do site** (TURBO ou não) abate a etiqueta
  (`turboCobrado()`); antes só o TURBO.
- **Resultado e margem:** os cartões de "Gasto com Anúncio" incluem o GMV
  Max do extrato do TikTok (a soma dos cartões = "ADS + campanhas"), e o
  gráfico de 14 dias deixou de vir zerado (a data do ADS vinha como objeto
  e não casava com o dia) e mostra o GMV Max.

Ficou como estava (decisão do Lira): comissão da Zaio (2%) fora;
lançamentos da tela Insumos rateados pelos pedidos embalados do período
(por isso a soma dos dias do gráfico "Evolução" pode diferir em centavos do
total do período quando há lançamento de Insumos).

## Pedidos de cada marketplace (02/12/2026)

Tela `/admin/painel/marketplaces/{shopee|mercado-livre|tiktok-shop|amazon|shein}`
(`MarketplacePedidosController`, conta em `PedidosDoMarketplace`, que só soma
`ContributionMargin::porItem()` por pedido). Por pedido:

- **Preço de venda** = nota de venda autorizada (sem nota, a receita);
- **Pago pela plataforma** = receita − taxa (`order_channel_fees`);
- **Descontos da plataforma** = preço de venda − pago;
- **Margem** = pago − custo − frete da loja − imposto − Zaio − insumo.

A soma das margens (sem a Zaio) − ADS − Flex + bônus − cobranças sem pedido é
o lucro do canal em `porCanal()`; a tela mostra essa ponte.

**Zaio:** `ZAIO_PERCENTUAL` (padrão 2) sobre o preço de venda, nos canais de
`ZAIO_CANAIS` (padrão Shopee, ML e TikTok). A tela de pedidos mostra a linha;
o painel só desconta com `ZAIO_NO_PAINEL=true` (desligado: revertido no #1795).

## Amazon pedido a pedido contra a SP-API (03/12/2026)

Auditoria de todos os pedidos da Amazon desde 01/10 (e dos anteriores com
lançamento depois de 15/09) contra a Finances API: todos os liquidados
batem; três casos de setembro não batiam e a regra mudou:

- **Repasse = tudo o que a Amazon lançou com o número do pedido** (venda,
  tarifa do DBA, reembolso, reclamação A-to-z). Taxa = receita da conta
  (`receitaSql`, produto + frete do cliente) − repasse, então receita − taxa
  é o valor da Amazon centavo a centavo, mesmo com frete do Bling diferente
  (#2126: 18,27 × 18,29). Antes o reembolso não entrava (#2694: A-to-z de
  R$ 112,71, a Amazon pagou −4,29 e o sistema mostrava 108,42).
- **Pedido antigo com lançamento novo** (reembolso de pedido criado antes da
  janela de 30 dias) é buscado inteiro pelo número (`buscarDoPedido`).
- **Pedido fora da venda** (estorno/devolução) com repasse real: o que sobrou
  entra em `cobrancasSemPedido` (#1872: −2,45 de comissão não devolvida).
- **Venda sem lançamento ainda:** taxa `estimate` pela fração taxa ÷ receita do
  último pedido liquidado do mesmo produto (sem histórico: média de 90 dias);
  a real substitui quando a Amazon lança.
- Shein: nenhum pedido desde 01/10/2026.

## Auditoria pedido a pedido contra as plataformas (03/12/2026)

Cada venda desde 01/10 conferida contra a fonte de cada canal. A regra é
uma só: **repasse do pedido = o que a plataforma paga**; taxa = receita −
repasse. Liquidado vem do razão/carteira/extrato (source `report`); o que
ainda não liquidou fica marcado como estimado na tela.

- **Mercado Livre** (`ConciliacaoMercadoPago::repasseMl`, razão em
  `mercado_pago_liberacoes`, `mercadopago:liberacoes` às 05:30 e o sync de
  saldo de hora em hora):
  - liberado: soma do razão do MP dos pagamentos da venda e do frete do
    comprador creditado à parte;
  - a liberar: líquido do pagamento − reembolsado + cobranças devolvidas,
    + frete do comprador pago à parte (`marketplace_shipment`, ligado pelo
    envio) só quando o pagamento tem cobrança de envio; sem cobrança de
    envio o ML desconta o frete na liberação (frete da API); no Flex nada;
  - o frete do comprador ligado ao pedido não entra mais como crédito sem
    pedido (contava duas vezes desde #1875/#1876); o sem pedido só pelo
    razão (o ML nem sempre credita);
  - venda cancelada/devolvida: o que o razão cobrou (frete de ida e volta,
    mediação) entra nas cobranças sem pedido, pelo mês da venda.
  - A regra bate com o razão em 286 de 286 vendas liberadas (out–dez/2026).
- **Shopee** (`ConciliacaoShopee`, `shopee:conciliar` às 05:50, carteira em
  `shopee_carteira_lancamentos`): liquidado = soma dos lançamentos da
  carteira do pedido (crédito + ajustes de devolução/compensação); a
  liquidar = escrow depois dos ajustes, relido todo dia (a comissão de
  afiliado entra depois da importação). Pedido fora da venda com dinheiro
  na carteira entra nas cobranças sem pedido; se a Shopee pagou (venda
  concluída lá e cancelada aqui por TO_RETURN recusado), o custo do
  produto sai junto. Recarga de ADS (SPM_DEDUCT) não é custo.
- **TikTok** e **Amazon**: ver seções dos PRs #1878 e #1877 (extrato e
  SP-API por pedido).

Conhecido e não mexido (regra do Lira, status de pedido): a Shopee manda
TO_RETURN → o pedido fica `cancelled`; se a devolução é recusada e a Shopee
conclui a venda, o status não volta. O financeiro conta o dinheiro pela
carteira; o status fica para o Lira decidir.
