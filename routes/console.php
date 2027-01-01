<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('mercadolivre:refresh-tokens')->everyThirtyMinutes();
// Melhor Envio (2026-11-09, #3978): renova o token antes de vencer mesmo sem uso; falha vai ao sino.
Schedule::command('melhorenvio:renovar-token')->dailyAt('06:10')->withoutOverlapping(10);
Schedule::command('orders:expire-abandoned')->everyFiveMinutes();
// "Compre 1, o 2º sai por R$ X" (pedido do Lira 27/11/2026, LeveDois): cupom do dia
// LEVE2+DDMM criado à meia-noite de São Paulo; de hora em hora confere (se a virada
// falhar, a hora seguinte cria). Não reativa o de hoje desligado no admin.
Schedule::command('loja:cupom-leve2')->hourlyAt(0)->timezone('America/Sao_Paulo')->withoutOverlapping(10);
// Boleto do Mercado Pago (2026-10-14): pago dias depois → pedido pago; vencido → cancela.
Schedule::command('mercadopago:conferir-boletos')->everyThirtyMinutes()->withoutOverlapping(25);
// Ofertas do dia da loja: a escolha automática das 00:05 (loja:ofertas-do-dia)
// foi desligada em 2026-10-18; a seção mostra só as Ofertas Relâmpago (VitrineHome).
// Carrinho abandonado (pedido 2026-10-10): 1º lembrete aos 50 min, depois
// 1 por dia por 7 dias (manhã, tarde e noite) — ver LembreteCarrinho.
// DESLIGADO em 2026-11-21 (decisão do Lira): substituído pela sequência
// nova abaixo (WhatsApp + e-mail, sem desconto). O código fica, mas não roda
// agendado: as duas juntas mandariam mensagens em dobro para o mesmo cliente.
// Schedule::command('loja:carrinho-abandonado')->everyTenMinutes()->withoutOverlapping(10);
// Sequência de carrinho abandonado (desde 2026-11-26): D+1 e D+3 WhatsApp,
// D+5 e-mail do Caderno KazaKora (matéria do produto), D+7 último WhatsApp,
// das 9h às 20h, nunca 2 no mesmo dia, sem desconto. --previa mostra o que falta.
// Ver docs/carrinho-abandonado.md. Conferir antes com --simular.
Schedule::command('loja:carrinho-abandonado-sequencia')->everyTenMinutes()->withoutOverlapping(10);
// Pedido do site: rastreio dos Correios (sem webhook) marca enviado/entregue
// e manda o WhatsApp "saiu para entrega" e "foi entregue" (AcompanharRastreioLoja).
// Rastreio internacional (dropshipping, 17TRACK, 28/11/2026): reserva do webhook 2x/dia; sem chave não faz nada.
Schedule::command('rastreio:internacional')->twiceDaily(9, 18)->timezone('America/Sao_Paulo')->withoutOverlapping(30);
// Suporte sem pedido identificado, parado há mais de 5 h: despedida da Manuela
// (pedido do Lira 01/01/2027). Conferir antes com --simular.
Schedule::command('whatsapp:despedida-sem-pedido')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('loja:acompanhar-rastreio')->everyThirtyMinutes()->withoutOverlapping(25);
// Pedido de avaliação 5 dias depois da entrega (pedido do Lira 2026-11-23):
// e-mail + WhatsApp (com modelo aprovado), uma vez por pedido. Conferir com --simular.
Schedule::command('loja:pedir-avaliacao')->hourly()->between('9:00', '21:00')->timezone('America/Sao_Paulo')->withoutOverlapping(55);
// Pré-postagens dos Correios (2026-11-16, AP623701379BR expirou sem ninguém
// ver): grava postada/entregue/expirada de cada etiqueta gerada nos últimos
// 60 dias, até 150 consultas por rodada (AcompanharPrePostagensCorreios).
Schedule::command('correios:acompanhar-pre-postagens')->cron('40 */2 * * *')->withoutOverlapping(110);
// Pedido do site com etiqueta do Melhor Envio (2026-11-09, #3978): o mesmo
// fluxo pela API do Melhor Envio (rastreio, postado, entregue, WhatsApp).
Schedule::command('melhorenvio:acompanhar')->everyThirtyMinutes()->withoutOverlapping(25);
// Pedidos do site que saíram pela J3: reserva do webhook de status (11/12/2026).
Schedule::command('j3:acompanhar')->everyThirtyMinutes()->withoutOverlapping(25);
Schedule::command('loja:avisar-retirada')->everyThirtyMinutes()->withoutOverlapping(25);
// Prazos de guarda da LGPD/Marco Civil (docs/privacidade-e-cookies.md).
Schedule::command('privacidade:limpar')->dailyAt('03:50');
// Carrinho abandonado (lead_checkout): 3 meses desde a última interação (decisão do Lira 2026-10-24).
Schedule::command('leads:limpar')->dailyAt('03:52')->withoutOverlapping(30);
// Limpeza do banco (pedido 2026-10-18; sino com 7 dias desde 21/12/2026): failed_jobs e notifications eram
// metade do banco e deixavam o backup horário lento. Jobs falhos ficam 15 dias.
Schedule::command('queue:prune-failed --hours=360')->dailyAt('03:55');
// Travas de frete vencidas há mais de 30 dias (pedido 2026-10-24).
// Inscrição da newsletter nunca confirmada sai depois de 30 dias (24/11/2026, LGPD: só o necessário).
// Lead de material gratuito sem interação há 12 meses (materiais.meses_guarda, 26/11/2026).
Schedule::command('model:prune', ['--model' => [\App\Modules\Checkout\Models\FreteTrava::class, \App\Modules\Newsletter\Models\NewsletterInscrito::class, \App\Modules\Materiais\Models\LeadMaterial::class]])->dailyAt('03:58');
Schedule::command('notificacoes:limpar')->dailyAt('03:57')->withoutOverlapping(60);
// marketplace:poll-labels NÃO roda mais agendado (removido 2026-08-05,
// pedido explícito do usuário — "cron nem precisa ter"). O pipeline de
// etiqueta agora é orientado a evento: CheckShipmentLabelJob dispara na
// hora que o frete é confirmado (ChannelShippingService::confirm()) e de
// novo a cada webhook do Mercado Livre (PokeMercadoLivreLabelChecksJob),
// com retry próprio de 5 em 5s por até 4h por envio. O comando continua
// existindo (`php artisan marketplace:poll-labels`) só como fallback manual
// de operação, não como parte do fluxo normal.
// Texto só muda 1x por dia — rodar 2x (00h/12h) é redundante de propósito,
// cobre o caso da tentativa da meia-noite falhar por instabilidade de rede.
// Busca de etiquetas a cada 2 min (2026-10-10, migração para a VPS): no
// homolog quem rodava isso era o agendador da Naia (kazakora-label-poll-tick),
// por fora do Laravel — sem ele a impressão automática para. Agora fica aqui.
Schedule::command('marketplace:poll-labels --no-interaction --quiet')->everyTwoMinutes()->withoutOverlapping(5);
// Relatórios por e-mail (pedido 2026-10-10; antes eram rotinas da Naia por
// fora, no homolog): resultado do dia e pedidos separados que foram
// cancelados às 11h. Destinatários em LOJA_EMAIL_RELATORIOS.
// Resultado às 06:30 com o dia anterior fechado (11/11/2026): depois do gasto
// de anúncio das 06:00, das cobranças das 05:50 e da conciliação das 05:40.
Schedule::command('loja:resultado-diario')->dailyAt('06:30')->withoutOverlapping(30);
// E-mail diário "pedidos separados foram cancelados" desligado a pedido do Lira (01/12/2026). O comando
// loja:cancelados-separados continua existindo para rodar na mão.
// Auditoria semanal do dinheiro que caiu (pedido do Lira em 12/11/2026): toda
// segunda de manhã (pedido de 17/11), a semana anterior fechada: quanto TikTok,
// Amazon, Mercado Livre, Shopee e os sites KazaKora/FerraKora renderam, o ADS
// e quanto separar para imposto, fornecedor, insumos e lucro. 08:00, depois
// da conciliação do Mercado Pago (05:40) e do gasto de ADS (06:00).
Schedule::command('financeiro:auditoria-semanal')->weeklyOn(1, '08:00')->withoutOverlapping(60);
// Pedido pago sem NF-e autorizada e sem etiqueta impressa (pedido 2026-10-19):
// de hora em hora, e-mail só quando aparece pedido novo travado.
Schedule::command('loja:nota-etiqueta-pendentes')->hourlyAt(10)->withoutOverlapping(30);
// Ofertas Relâmpago da home (pedido do Lira em 04/12/2026): produtos dos anúncios ativos
// da Meta (KazaKora). A home só lê o cache que este comando grava.
Schedule::command('loja:ofertas-anuncios-meta')->hourlyAt(15)->withoutOverlapping(30);
Schedule::command('daily-text:fetch')->twiceDaily(0, 12);

// Reconciliação periódica pedido/faturamento (2026-08-06) — rede de
// segurança pro caso de um webhook se perder por qualquer motivo (fila
// parada, instabilidade do canal, etc.). Idempotente
// (OrderImportService::importNormalized() já detecta pedido existente),
// seguro rodar de hora em hora. Sem --desde/--ate, os dois comandos
// escopam pro mês corrente por padrão (pedido explícito do usuário) — não
// varre o histórico inteiro a cada execução.
/**
 * AS TRÊS CONFERÊNCIAS DO DIA — pedido do usuário em 2026-09-10, no dia em
 * que uma venda da Shopee (260910M2M4KAK5) ficou 24h fora do sistema, sem
 * nota e sem etiqueta, e ele descobriu abrindo o painel do canal.
 *
 * A varredura de hora em hora abaixo já existia e não salvou: ela falhava
 * no MESMO pedido a cada hora e só reclamava num console que ninguém lê.
 * Por isso estas rodadas vêm junto com o alerta por e-mail (ver
 * OrderImportFailedNotification) — sem o e-mail, mais cron é mais silêncio.
 *
 * 06:00 — o dia anterior inteiro (a madrugada é onde a venda some sem
 *         ninguém por perto).
 * 12:00 — o dia anterior + o dia corrente até agora.
 * 18:00 — o dia corrente, antes de fechar a expedição.
 *
 * A data é calculada a cada `schedule:run`, então no disparo ela é sempre
 * a do dia certo. Importação é idempotente: rodar de novo não duplica.
 */
foreach (['orders:sync-shopee', 'orders:sync-mercadolivre'] as $comando) {
    Schedule::command($comando.' --desde='.now()->subDay()->toDateString().' --ate='.now()->subDay()->toDateString())
        ->dailyAt('06:00')
        ->withoutOverlapping(30);

    Schedule::command($comando.' --desde='.now()->subDay()->toDateString().' --ate='.now()->toDateString())
        ->dailyAt('12:00')
        ->withoutOverlapping(30);

    Schedule::command($comando.' --desde='.now()->toDateString().' --ate='.now()->toDateString())
        ->dailyAt('18:00')
        ->withoutOverlapping(30);
}

// Magalu (22/12/2026): a API direta não tinha webhook nem cron e 4 vendas
// aprovadas ficaram só no painel da Magalu. Mesmas 3 rodadas do dia dos
// outros canais + a varredura de 10 em 10 min (janela de 7 dias, só entra
// o que ainda não existe).
Schedule::command('orders:sync-magalu --desde='.now()->subDay()->toDateString().' --ate='.now()->subDay()->toDateString())
    ->dailyAt('06:00')->withoutOverlapping(30);
Schedule::command('orders:sync-magalu --desde='.now()->subDay()->toDateString().' --ate='.now()->toDateString())
    ->dailyAt('12:00')->withoutOverlapping(30);
Schedule::command('orders:sync-magalu --desde='.now()->toDateString().' --ate='.now()->toDateString())
    ->dailyAt('18:00')->withoutOverlapping(30);
Schedule::command('orders:sync-magalu --dias=7')->everyTenMinutes()->withoutOverlapping(9);

Schedule::command('orders:sync-mercadolivre')->hourlyAt(3);
Schedule::command('orders:sync-shopee')->hourlyAt(5);
// Chat da Shopee no admin (Atendimento > Shopee): não lidas e recentes a cada 2 min.
Schedule::command('shopee:chat-sync')->everyTwoMinutes()->withoutOverlapping(5);
// Vigia das notas que a Shopee recusou na alta demanda ("cannot accept invoices yet"): reenvia até aceitar.
Schedule::command('shopee:vigia-notas')->everyFifteenMinutes()->withoutOverlapping(14);
// Vigia das notas do Mercado Livre (16/12): envio liberado em invoice_pending sem a nota reenviada deixava o pedido sem etiqueta.
Schedule::command('mercadolivre:vigia-notas')->everyFifteenMinutes()->withoutOverlapping(14);
// Vigia de etiquetas (regra do Lira 15/12): etiqueta pronta e nunca impressa (ou com impressão falha) vai para a impressora.
Schedule::command('etiquetas:vigia')->everyTenMinutes()->withoutOverlapping(9);
// Recuperação de pedido Shopee aguardando pagamento (1 mensagem por pedido; regras no serviço).
Schedule::command('shopee:recuperar-pagamento')->everyTenMinutes()->withoutOverlapping(15)
    ->when(fn () => (bool) config('services.shopee.recuperar_pagamento'));
// Mensagens de comprador da Amazon (e-mail) e do TikTok Shop (API) — canal sem configuração é pulado.
Schedule::command('atendimento:chat-sync')->everyTwoMinutes()->withoutOverlapping(5);
// Rede de segurança do webhook (2026-10-11, produção na VPS): venda de hoje
// da Shopee e do Mercado Livre a cada 2 min, como já é no TikTok. Se o aviso
// do canal se perder (painel apontando pro lugar errado, canal fora do ar),
// a venda entra em no máximo 2 min em vez de 1 h. Barato: só o dia de hoje.
Schedule::command('orders:sync-shopee --desde='.now()->toDateString())->everyTwoMinutes()->withoutOverlapping(5);
Schedule::command('orders:sync-mercadolivre --desde='.now()->toDateString())->everyTwoMinutes()->withoutOverlapping(5);
// Amazon via Bling (2026-09-25): o webhook é o caminho principal; isto é
// só a rede de segurança. Janela de 2 dias, NÃO o mês inteiro como os
// outros canais: pedido Amazon entra como pago e a NF-e dele é NOSSA — um
// passe do mês inteiro emitiria nota automática pra toda venda antiga que
// o Bling já tinha antes da integração existir. Carga de período maior só
// na mão, conferindo antes (orders:sync-amazon --desde=...).
Schedule::command('orders:sync-amazon --desde='.now()->subDays(2)->toDateString())->hourlyAt(7)->withoutOverlapping(30);

// Confirmação de envio na Amazon pela SP-API (ver ConfirmAmazonShipment):
// pega os que ficaram pendentes — principalmente os postados antes da
// conta SP-API ser conectada. Sem conta conectada, não faz nada.
Schedule::command('amazon:confirmar-envios')->hourlyAt(9)->withoutOverlapping(30);

// Pagamento pendente na Amazon (boleto, regra do Lira 2026-10-16): cada
// pedido é conferido de 24 em 24 h; pago libera NF-e e etiqueta, cancelado
// lá cancela aqui, pendente no 8º dia cancela só no KazaKora.
Schedule::command('amazon:pagamentos-pendentes')->hourlyAt(11)->withoutOverlapping(30);

// Taxa real das vendas da Amazon pela SP-API (Finances), no lugar da coleta
// pela tela da Seller Central na Cora Box, desligada em 2026-10-17. De hora
// em hora aos 35 min: a última do dia (23:35) entra antes do resultado das
// 23:50, e a vigia (aos 15) já vê a execução anterior. Idempotente.
Schedule::command('amazon:taxas-reais --dias=30')->hourlyAt(35)->withoutOverlapping(30);

// Garantia específica pro Mercado Livre (pedido explícito 2026-08-29,
// "pedido embalado continua na fila mesmo depois do ponto de coleta
// escanear o pacote... preferir webhook, mas manter verificação periódica
// como garantia") — orders:sync-mercadolivre acima NÃO cobre isso: ele
// relê o pedido no nível de PEDIDO, e o Mercado Livre nunca reflete
// entrega ali (só no sub-recurso shipment, ver ShipmentService::
// processWebhook()).
//
// DEVOLVIDO 2026-09-11: esta linha sumiu em 2b7d3c3 (31/08), num arquivo
// antigo copiado por cima do servidor via SCP — ninguém decidiu tirar. Sem
// ela, pedido cujo webhook de envio se perdeu ficava "pago" pra sempre; e
// como o webhook só atualizava UM pedido do carrinho, os irmãos #894,
// #1300, #1368 e #1541 ficaram parados na fila. Ensaio no dia: 55 envios
// pagos nos últimos 60 dias = 55 consultas por rodada, e só esses 4 mudavam.
Schedule::command('orders:poll-mercadolivre-shipment-status')->everyThirtyMinutes()->withoutOverlapping(25);
// TikTok Shop via Bling. Idempotente e silencioso (não falha o schedule)
// quando o Bling ainda não foi conectado ou a loja do TikTok Shop ainda
// não foi configurada.
//
// Pedido explícito 2026-08-31 ("preciso de uma sincronia em tempo real —
// saiu a venda lá, cai no KoraSync já"): sem webhook documentado do lado
// do Bling pra pedidos/vendas, a saída real é poll frequente — de 2 em 2
// min, escopado só pro dia de hoje (barato: poucos pedidos, cache de 2min
// em BlingOrderService::listOrders() evita nova chamada à API se rodar 2x
// no mesmo intervalo de 2min). O passe de hora em hora abaixo continua
// existindo como rede de segurança de período maior (mês inteiro).
Schedule::command('orders:sync-tiktok --desde='.now()->toDateString())
    ->everyTwoMinutes()
    ->withoutOverlapping(5);

Schedule::command('orders:sync-tiktok')->hourlyAt(13);

// Taxa estimada do TikTok (o Bling não traz a comissão) até o extrato
// real chegar — ver TikTokFeeEstimator. Pedido do usuário 2026-10-06.
Schedule::command('orders:estimar-taxas-tiktok')
    ->everyTenMinutes()
    ->withoutOverlapping(10);

// A NF-e do TikTok Shop é emitida pelo Bling desde 02/09/2026 (ver
// services.bling.invoice_issuer_channels), e a emissão lá é assíncrona —
// quando o pedido chega pelo webhook a nota quase nunca existe ainda.
// Esta varredura fecha isso: pedido pago sem nota (ou com nota sem XML)
// tenta de novo a cada 5 min. Sai sozinha do ar se a chave for desligada.
Schedule::command('invoices:sync-bling')->everyFiveMinutes()->withoutOverlapping(10);

// Nota que não saiu trava a etiqueta: Shopee e Mercado Livre só liberam o
// envio depois de aceitar a NF-e. O retry do próprio job são 3 tentativas
// em ~15 min — passou disso, o pedido ficava parado pra sempre esperando
// alguém olhar. Foi o que segurou 5 pedidos do ML até 2026-09-07, todos
// por problemas JÁ corrigidos no código (rejeição 232 da IE, 539 da
// numeração duplicada, e um que nunca chegou a emitir).
//
// De 15 em 15 minutos, com espera de 30 min por nota pra não martelar a
// SEFAZ com o mesmo erro. Nota autorizada segue sozinha o resto do
// caminho até a impressora — ver RetryStuckInvoices.
Schedule::command('nfe:retry-stuck')->everyFifteenMinutes()->withoutOverlapping(20);

// Contingência SVC-AN (11/12/2026, SEFAZ-SP fora desde 01:05): liga depois
// de falhas seguidas com a SEFAZ-SP e desliga quando ela volta a responder.
Schedule::command('nfe:contingencia verificar')->everyFiveMinutes()->withoutOverlapping(10);

// Produto novo do TikTok nasce no Bling SEM NCM (a integração dele não
// preenche dado fiscal), e sem NCM a nota não emite — foi o que travou a
// primeira venda pelo caminho novo, o pedido #1216. Empurra o NCM do
// nosso catálogo pra lá antes que a primeira venda do produto aconteça.
// Só preenche o que está vazio no Bling, nunca sobrescreve.
Schedule::command('bling:sync-fiscal')->everyThirtyMinutes()->withoutOverlapping(20);

// Pedido que o canal já despachou mas que nunca recebeu o clique de
// separar fica na fila do KoraSync pra sempre — a fila é `paid` +
// `packed_at IS NULL`, e ninguém clica em "separar" num pedido que já foi
// embora. Foi assim que a fila chegou a 211 cards, o mais antigo de
// 06/08. Roda de madrugada porque reconsulta canal a canal.
Schedule::command('separation:close-shipped')->dailyAt('04:30')->withoutOverlapping(60);

// Card de separação sem foto é inaceitável (pedido do usuário, 2026-09-05:
// é pela imagem que o operador confere o que embalar). O auto-import já
// busca a foto na hora da venda; esta varredura cobre o que ficou pra trás
// e o produto cujo canal estava fora do ar naquele instante.
Schedule::command('catalog:fill-missing-images')->hourlyAt(17)->withoutOverlapping(30);

// Rede de segurança pro caso de autoImportProduct() falhar na hora do
// import (API do canal fora do ar naquele instante) — sem isso o item
// ficava sem produto/SKU vinculado pra sempre (achado real 2026-08-19,
// quase causou embalagem errada no KoraSync — ver RelinkUnmappedMarketplaceItems).
Schedule::command('marketplace:relink-unmapped-items')->everyThirtyMinutes();

// Gasto real com anúncio (Shopee Ads + Mercado Ads) pro painel de lucro
// líquido — pedido explícito 2026-08-09. Cedo o suficiente pra já estar
// pronto quando o admin abrir o dashboard financeiro de manhã; janela de
// 3 dias (padrão do comando) corrige sozinha o número parcial do dia
// anterior, que a Shopee ainda ajusta por umas horas depois da virada.
Schedule::command('ads:sync-spend')->dailyAt('06:00');
// Correção do financeiro (2026-10-31): o e-mail das 23h50 saía com o ADS do dia
// incompleto (29/10: 43,29 no e-mail, 219,09 no dia seguinte).
Schedule::command('ads:sync-spend')->dailyAt('23:30');
// Cobranças sem pedido (Full e Minha página do ML, DIFAL da Shopee).
Schedule::command('financeiro:lancamentos')->dailyAt('05:50')->withoutOverlapping(30);
// Estratégia Shopee (2026-10-14): campanhas de ADS por dia, só leitura.
// De hora em hora porque o dia corrente muda; 3 dias corrige o anterior.
Schedule::command('shopee:ads-campanhas')->hourlyAt(35)->withoutOverlapping(30);
// Oferta Relâmpago da Shopee (pedido 2026-10-17): às 22h agenda os itens da
// lista para a Relâmpago de amanhã (horário de 00h a 24h). A Shopee só aceita
// item em Relâmpago futura, então 22h deixa margem para conferir antes da
// meia-noite. Só com SHOPEE_RELAMPAGO_AUTOMATICO=true (OK do Lira).
Schedule::command('shopee:relampago-agendar')
    ->dailyAt('22:00')
    ->when(fn () => (bool) config('services.shopee.relampago_automatico'))
    ->withoutOverlapping(30);

// Saldo disponível pra saque do Mercado Pago — pedido explícito
// 2026-08-09/10. Roda de hora em hora (não diário como o de cima): o
// relatório da própria Mercado Pago leva ~15-20min pra ficar pronto depois
// de pedido, então precisa de várias janelas ao longo do dia pra sempre ter
// um relativamente fresco — rodando só 1x/dia o saldo ficaria "velho" a
// maior parte do tempo.
Schedule::command('ads:sync-wallet-balance')->hourlyAt(19);

// Fechamento quinzenal do Mercado Envios Flex — pedido explícito
// 2026-08-10. Roda todo dia (o comando mesmo decide se hoje é dia de
// fechar, dia 15 ou fim do mês — ver CheckFlexBillingCycle) em vez de
// tentar agendar direto pro "último dia do mês" (Schedule não tem esse
// helper nativo, e um cron fixo em "30" erraria fevereiro e os meses de
// 31 dias).
Schedule::command('flex:check-billing-cycle')->dailyAt('07:00');

// Envios Flex depois que saem daqui — pedido explícito 2026-09-11 (a
// bicicleta do #1384, cancelada com o produto fora e sem rota iniciada no
// ML). De 30 em 30 min: reconsulta no ML o que ainda pode mudar e recalcula
// os alertas (o de "entregador não iniciou a rota" depende só do relógio).
Schedule::command('flex:acompanhar-envios')->everyThirtyMinutes()->withoutOverlapping(25);

// Controle de devoluções (2026-10-06): reconsulta ML e Shopee e recalcula
// prazos e alertas. O webhook do ML já traz reclamação nova na hora; isto
// é a rede de segurança e o que pega a Shopee (sem push de devolução).
Schedule::command('devolucoes:sincronizar')->everyThirtyMinutes()->withoutOverlapping(25);
// Etiqueta de Devolução PAC (Lira 2026-10-31): rastreio dos Correios (sem webhook);
// entregue dispara a nota e avisa no sino (AcompanharDevolucaoPac).
Schedule::command('devolucoes:acompanhar-pac')->everyTenMinutes()->withoutOverlapping(15);

// Pedido cancelado no canal com NF-e autorizada (Lira, 2026-10-26: "sem
// multa"). Até 24h da autorização a nota é cancelada na SEFAZ, sem multa
// (de 10 em 10 min, com folga antes das 24h). Passou disso, todo dia às
// 08:20 sai sozinha a NF-e de devolução. Venda que valeu (config
// nfe.vendas_que_valeram, bpp_covered) fica de fora das duas.
// Desde 2026-10-29 o webhook que cancela o pedido já cancela a nota na hora
// (CancelarNotaDoPedidoCanceladoJob); erro vira alerta em Sistema › Alertas.
// Às 22h e às 9h a rodada rechecha as marcadas com erro sem a espera de 1h
// (Lira, 2026-10-29).
Schedule::command('nfe:cancelar-pedidos-cancelados')->everyTenMinutes()->withoutOverlapping(15);
Schedule::command('nfe:cancelar-pedidos-cancelados --checagem')->twiceDailyAt(9, 22)->timezone('America/Sao_Paulo')->withoutOverlapping(15);
Schedule::command('devolucoes:vendas-canceladas --automatico')->dailyAt('08:20')->withoutOverlapping(60);

// Retenção das imagens do comprovante do KoraFlex: cumpre o prazo prometido
// no consentimento, MENOS recibo retido como prova ou com pendência aberta
// (ver PurgeKoraFlexReceiptImages). Existia desde 2026-09-10, mas nunca
// tinha sido agendado.
Schedule::command('koraflex:limpar-recibos')->dailyAt('03:40');

// Radar de MKT Digital: alimenta a tela Admin > MKT Digital com criativos
// mapeados, oportunidades de PDF e matriz regional de checkout. Roda de
// madrugada para não disputar rede com operação e mantém cache/arquivo local
// mesmo quando fontes públicas bloqueiam scraping ao vivo.
Schedule::command('digital-marketing:scan')->dailyAt('03:20')->withoutOverlapping(60);

// Vendas agendadas pelo canal (Coleta/Places do Mercado Livre, etiqueta só
// liberada perto de uma data futura) — pedido explícito 2026-08-14, depois
// do pedido #278 (agendado pro dia 17, ninguém do time sabia por que a
// etiqueta não saía). 2x/dia em horário comercial (8h abrindo o dia, 15h
// pra pegar quem só chega de tarde) — silencioso quando não há nada a
// avisar, ver NotifyScheduledShipmentsCommand.
Schedule::command('marketplace:notify-scheduled-shipments')->twiceDaily(8, 15);

// Liberação operacional das vendas agendadas do Mercado Livre — pedido
// explícito 2026-08-31 ("a partir das 6h da manhã, roda uma cron que
// verifica via API se existe pedido pra enviar, emite NF-e se faltar,
// imprime etiqueta, deixa disponível pro KoraSync"). A 1ª passada do dia
// (06:00) leva --sync, que reimporta pedidos recentes do Mercado Livre —
// deixa o orders:sync-mercadolivre horário rodar de novo depois sem
// conflito (withoutOverlapping). As passadas seguintes, de 30 em 30 min
// até as 21h, batem de novo na API do canal pra cada envio agendado ainda
// sem etiqueta — não só relêem o que já está salvo — pra pegar rápido
// tanto a etiqueta liberando quanto o canal corrigindo a data prometida
// (ver BUG REAL 2026-08-31 no docblock de ReleaseMercadoLivreScheduledShipments:
// antes disso, uma data errada gravada na 1ª confirmação podia ficar
// escondida por dias sem ninguém perceber).
Schedule::command('marketplace:release-scheduled-mercadolivre --sync')
    ->dailyAt('06:00')
    ->withoutOverlapping(60);

Schedule::command('marketplace:release-scheduled-mercadolivre')
    ->everyThirtyMinutes()
    ->between('06:30', '21:00')
    ->withoutOverlapping(60);

// Avaliações Shopee alimentam a resposta automática da Manuela/Naia.
// Roda a cada 4 minutos porque resposta pública atrasada prejudica a loja;
// falhas ficam registradas no banco, em log PT-BR e notificam administradores.
// Só Shopee: o Mercado Livre entra só pelo reviews:coletar, rodado à mão.
// O reviews:coletar NÃO é agendado (Lira 2026-10-22): ele importa à mão
// para escolher quais avaliações aparecem na loja.
Schedule::command('reviews:sync --canal=shopee')->cron('*/4 * * * *');
Schedule::command('video-downloads:clean')->hourlyAt(23);
// Fechamento fiscal do mês anterior por e-mail, pro contador (pedido
// 2026-10-09: "todo primeiro dia após o final do mês quero o email").
Schedule::command('fiscal:fechamento-mensal')->monthlyOn(1, '07:00')->withoutOverlapping(60);
// UFESP do ano (multa do cancelamento fora do prazo): só consulta as
// fontes enquanto o valor do ano não estiver gravado.
Schedule::command('fiscal:atualizar-ufesp')->dailyAt('06:10');
// Conciliação fiscal autônoma (pedido do Lira em 12/11/2026: "se foi
// cancelado ou devolvido o sistema tem que fazer automático, com alerta").
// 07:30 confere e inutiliza os números da série sem nota há mais de 3 dias
// (só produção com nfe.ambiente=producao); 19:00 só confere. Os alertas vão
// para Sistema › Alertas, tipo fiscal_conciliacao.
Schedule::command('fiscal:conciliar --executar')->dailyAt('07:30')->withoutOverlapping(60);
Schedule::command('fiscal:conciliar')->dailyAt('19:00')->withoutOverlapping(60);
// Nota do Bling pendente há mais de 7 dias saía da passada de 5 min
// (11 pedidos do TikTok de 5 a 19/10). Uma vez por dia, 60 dias, só o que
// ainda não está autorizado (pedido do Lira em 12/11/2026).
Schedule::command('invoices:sync-bling --dias=60 --so-nao-autorizadas')->dailyAt('06:40')->withoutOverlapping(60);
// Conteúdo do anúncio da página do produto (pedido 2026-10-09): benefícios e
// descrição em blocos gerados pelo Gemini (regra própria se ele falhar), só
// pra produto ativo novo ou que mudou — lote pequeno pra não estourar cota.
// DESLIGADO 20/12/2026 (Lira): economia da API do Gemini; o conteúdo já gerado continua na página.
// Schedule::command('produtos:gerar-conteudo-anuncio --limite=10')->cron('7,21,37,51 * * * *')->withoutOverlapping(30);

// Métricas do Horizon (gráficos de vazão e tempo das filas), 2026-10-11.
Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Vídeos da embalagem ficam 90 dias (2026-10-11).
Schedule::command('videos:limpar-embalagem')->dailyAt('03:30');

// Conciliação do Mercado Pago (2026-10-11): o que entrou de verdade em cada
// venda do ML e do site, estornos e bônus do Flex. 60 dias pra pegar
// devoluções e mediações que fecham depois.
// Razão do Mercado Pago (auditoria de 03/12/2026): linhas dos relatórios de
// liberação, antes da conciliação, que usa o que foi liberado de fato.
Schedule::command('mercadopago:liberacoes')->dailyAt('05:30')->withoutOverlapping(10);

// Repasse real da Shopee (auditoria de 03/12/2026): carteira (liquidado) e
// escrow relido (a liquidar), antes do e-mail e do painel da manhã.
Schedule::command('shopee:conciliar')->dailyAt('05:50')->withoutOverlapping(60);
Schedule::command('mercadopago:conciliar')->dailyAt('05:40')->withoutOverlapping(60);

// Pagamento ao fornecedor (30/11/2026): o Lira retira o produto sem pagar e
// paga quando a plataforma deposita a venda. Depois da conciliação do Mercado
// Pago (05:40) e do demonstrativo do TikTok (madrugada), confere todo dia às
// 07h o que caiu. Desde 21/12/2026 a rodada diária só atualiza a tela Conta do
// fornecedor; o aviso sai uma vez, na segunda às 08:30 (dia de pagar a Kicool).
Schedule::command('fornecedor:repasses')->dailyAt('07:00')->withoutOverlapping(30);
// Toda noite (pedido do Lira, 21/12/2026): busca o que ML/Mercado Pago e Shopee
// liberaram no dia e soma no card "Pagar na segunda" da tela.
Schedule::command('fornecedor:atualizar')->dailyAt('23:30')->withoutOverlapping(60);
Schedule::command('fornecedor:segunda')->weeklyOn(1, '08:30')->withoutOverlapping(30);
// Pedido embalado no KoraSync entra sozinho na conta da Kicool (21/12/2026).
Schedule::command('fornecedor:registrar --embalados')->everyFifteenMinutes()->withoutOverlapping(10);

// Coleta financeira do TikTok e da Amazon parada: a Manuela avisa o Lira
// no WhatsApp com o motivo (2026-10-16). Falha que o próprio agente relata
// já avisa na hora (RelatoriosTikTok::avisar e /api/financeiro/coletas/falha).
Schedule::command('financeiro:vigiar-coletas')->hourlyAt(43)->withoutOverlapping(10);

// Coleta parada (demonstrativo TikTok, pedidos TikTok/Shopee/ML, taxas da
// Amazon): e-mail para ALERTA_COLETA_EMAIL quando cai e quando volta
// (24/11/2026; o aviso pelo WhatsApp estava desligado e o demonstrativo
// ficou 3 dias parado sem ninguém saber).
Schedule::command('loja:vigiar-coletas')->hourlyAt(47)->withoutOverlapping(10);

// Beauty Kora (2026-10-12): pedido pago no checkout da Hostinger vira
// "pago" aqui. Sem token configurado o comando só avisa e sai.
Schedule::command('beautykora:conciliar-pagamentos')->everyFiveMinutes()->withoutOverlapping(10);
// DESLIGADO 20/12/2026 (Lira): economia da API do Gemini.
// Schedule::command('beautykora:gerar-conteudo')->hourlyAt(27)->withoutOverlapping(30);

// Diagnóstico do Cauê (Shopee) e do Diego (Mercado Livre) no dashboard
// (2026-10-11): só leitura das APIs, a cada 3 h.
Schedule::command('marketplace:diagnostico')->cron('20 */3 * * *')->withoutOverlapping(60);

// Tabela de estados e municípios do IBGE usada na NF-e (2026-10-15):
// atualiza 1x por mês; se a API falhar não apaga nada.
Schedule::command('ibge:sincronizar')->monthlyOn(1, '04:10')->withoutOverlapping(30);

// Base IP → estado da tela Visitas ao site (2026-10-24): a DB-IP publica
// a do mês nos primeiros dias.
Schedule::command('geoip:atualizar')->monthlyOn(5, '04:30')->withoutOverlapping(30);

// Tabela de frete por localidade (2026-10-25): localidades dos Correios e
// PAC/SEDEX das 4 categorias de tamanho, de novo todo mês (só agenda o job).
// Dia 1 às 06:00 de São Paulo (pedido do Lira 2026-10-25).
Schedule::command('frete:tabela-localidades')->monthlyOn(1, '06:00')->timezone('America/Sao_Paulo')->withoutOverlapping(60);

// Lentidão da página de produto (tarefa 3878, 06/11): no minuto :00 22% das
// páginas de produto passavam de 1 s e no :15, 38%, com as rotinas de hora em
// hora e de 15 em 15 min rodando juntas. Elas foram espalhadas em minutos
// próprios (sync ML :03, Shopee :05, Amazon :07/:09/:11, TikTok :13, fotos
// :17, saldo ADS :19, vídeos :23, BeautyKora :27, coletas :43, conteúdo de
// anúncio 7/21/37/51). Miniaturas das fotos de avaliação antigas, até zerar.
Schedule::command('avaliacoes:miniaturas --limite=2000')->hourlyAt(29)->withoutOverlapping(60);

// Funil dos infoprodutos e mapa de cliques (2026-11-19): totais por dia e
// limpeza dos eventos brutos com mais de 90 dias; prints das páginas medidas
// (fundo do mapa de cliques) quando a página muda ou o print passa de 24 h.
Schedule::command('infoprodutos:consolidar')->dailyAt('03:45')->withoutOverlapping(60);
Schedule::command('comportamento:prints')->hourlyAt(17)->withoutOverlapping(50)->runInBackground();
// Todas as páginas das lojas e landings de madrugada (2026-11-20): o print já
// está pronto quando o Lira abre a tela Comportamento.
Schedule::command('comportamento:prints --todas --limite=1000 --dias=3')->dailyAt('02:20')->withoutOverlapping(240)->runInBackground();

// Livros digitais da Promoção PDFs (24/11/2026): confere se o PDF de cada
// livro ativo (e dos ganhos em pedidos recentes) está no servidor e avisa o
// Lira por e-mail e no sino quando falta, uma vez até resolver. O e-mail do
// pedido de teste tinha saído com menos livros do que a página prometia.
Schedule::command('livros:conferir')->dailyAt('07:40')->withoutOverlapping(30);
// Planilha da Zaio no painel financeiro (27/11/2026).
Schedule::command('zaio:planilha')->dailyAt('06:50')->withoutOverlapping(30);

// Resumo do blog por e-mail para a newsletter (pedido do Lira 24/11/2026).
// DESLIGADO por padrão: liga com NEWSLETTER_BLOG_AGENDADO=true no .env
// (frequência em NEWSLETTER_BLOG_FREQUENCIA=diario|semanal, hora em
// NEWSLETTER_BLOG_HORA). Semanal sai na sexta. Diário pode sair só em alguns
// dias da semana com NEWSLETTER_BLOG_DIAS (Lira 02/12/2026: seg, qua e sex às
// 7h30, com as notícias do dia; o blog publica às 7h). Ver config/newsletter.php.
if (config('newsletter.blog_agendado')) {
    $resumoBlog = Schedule::command('newsletter:blog')->timezone('America/Sao_Paulo')->withoutOverlapping(30);
    $horaBlog = (string) config('newsletter.blog_hora', '10:00');
    $diasBlog = (array) config('newsletter.blog_dias', []);
    if (config('newsletter.blog_frequencia') === 'semanal') {
        $resumoBlog->weeklyOn(5, $horaBlog);
    } elseif ($diasBlog !== []) {
        $resumoBlog->days($diasBlog)->at($horaBlog);
    } else {
        $resumoBlog->dailyAt($horaBlog);
    }
}
