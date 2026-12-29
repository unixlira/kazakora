<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'mercadolivre' => [
        'app_id' => env('ML_APP_ID'),
        'client_secret' => env('ML_CLIENT_SECRET'),
        'redirect_uri' => env('ML_REDIRECT_URI'),
        'webhook_url' => env('ML_WEBHOOK_URL'),
        'api_base_url' => env('ML_API_BASE_URL', 'https://api.mercadolibre.com'),
        'auth_url' => env('ML_AUTH_URL', 'https://auth.mercadolivre.com.br/authorization'),
        'token_url' => env('ML_TOKEN_URL', 'https://api.mercadolibre.com/oauth/token'),
    ],

    'mercadopago' => [
        'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
        'public_key' => env('MERCADOPAGO_PUBLIC_KEY'),
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        'api_base_url' => env('MERCADOPAGO_API_BASE_URL', 'https://api.mercadopago.com'),
        // Modo teste do CHECKOUT (pedido 2026-10-10): com MERCADOPAGO_MODO_TESTE=true
        // e as credenciais de teste preenchidas, Pix e cartão da loja usam a
        // conta de teste (sandbox). O token real acima continua valendo para
        // o resto (saldo da carteira no painel financeiro). Ver
        // App\Services\MercadoPago\CredenciaisCheckout.
        'modo_teste' => (bool) env('MERCADOPAGO_MODO_TESTE', false),
        'teste_access_token' => env('MERCADOPAGO_TESTE_ACCESS_TOKEN'),
        'teste_public_key' => env('MERCADOPAGO_TESTE_PUBLIC_KEY'),
        // App próprio criado no painel de desenvolvedor do Mercado Pago
        // (developers.mercadopago.com.br — separado do app do Mercado
        // Livre, mesmo sendo a mesma empresa) — pedido explícito
        // 2026-08-09, pra tentar acessar saldo de conta que o app do ML
        // não libera (ver ShopeeWalletService/FinancialDashboardController,
        // "walletBalances.mercado_livre"). "ID do aplicativo" e "Chave
        // secreta" do painel deles = client_id/client_secret aqui.
        'client_id' => env('MERCADOPAGO_CLIENT_ID'),
        'client_secret' => env('MERCADOPAGO_CLIENT_SECRET'),
        'redirect_uri' => env('MERCADOPAGO_REDIRECT_URI', env('APP_URL').'/api/mercadopago/callback'),
        'auth_url' => env('MERCADOPAGO_AUTH_URL', 'https://auth.mercadopago.com.br/authorization'),
    ],

    /**
     * 17TRACK (28/11/2026): rastreio dos pacotes de fornecedor estrangeiro
     * (dropshipping, AliExpress/Cainiao). Sem chave fica desligado e a tela de
     * rastreio continua como antes. O plano grátis tem cerca de 100 registros
     * por mês: cota_mes trava os registros novos ao chegar no limite.
     */
    'seventeen_track' => [
        'key' => env('SEVENTEEN_TRACK_KEY'),
        'url' => env('SEVENTEEN_TRACK_URL', 'https://api.17track.net/track/v2.2'),
        'timeout' => (int) env('SEVENTEEN_TRACK_TIMEOUT', 10),
        'cota_mes' => (int) env('SEVENTEEN_TRACK_COTA_MES', 100),
    ],

    'melhorenvio' => [
        'client_id' => env('MELHORENVIO_CLIENT_ID'),
        'client_secret' => env('MELHORENVIO_CLIENT_SECRET'),
        'redirect_uri' => env('MELHORENVIO_REDIRECT_URI'),
        'api_base_url' => env('MELHORENVIO_API_BASE_URL', 'https://sandbox.melhorenvio.com.br/api/v2'),
        'auth_url' => env('MELHORENVIO_AUTH_URL', 'https://sandbox.melhorenvio.com.br/oauth/authorize'),
        'token_url' => env('MELHORENVIO_TOKEN_URL', 'https://sandbox.melhorenvio.com.br/oauth/token'),
    ],

    /**
     * KoraFlex — o app de celular que bipa o QR da etiqueta do Flex e
     * registra "pronto pra coleta". Ver FlexPickupService.
     */
    'koraflex' => [
        // Token PRÓPRIO do celular, separado do PRINT_AGENT_TOKEN de
        // propósito (ver AuthenticateKoraFlex): celular sai do prédio.
        'token' => env('KORAFLEX_TOKEN'),

        // Horário de corte do despacho, "HH:MM" (padrão 12:00, definido
        // pelo usuário em 2026-09-10). Venda fechada depois dele entra na
        // lista do dia SEGUINTE — a regra inteira em FlexPickupService::
        // janela(). Mudar aqui não exige deploy do app.
        'cutoff' => env('KORAFLEX_CUTOFF', '12:00'),

        // Por quanto tempo a assinatura e a FOTO do entregador ficam
        // guardadas. Elas existem pra resolver dúvida sobre entrega, e
        // dúvida de entrega não aparece seis meses depois — guardar foto de
        // pessoa pra sempre não é "cuidado", é acúmulo. Ver o comando
        // koraflex:limpar-recibos (o recibo em si, com hora e lista de
        // pacotes, permanece; só as imagens somem).
        'receipt_retention_days' => (int) env('KORAFLEX_RECEIPT_RETENTION_DAYS', 180),

        // Quantas horas depois da entrega ao entregador o Mercado Livre
        // ainda pode não mostrar a rota iniciada antes de virar alerta na
        // tela Envios Flex (2026-09-11: "tem entregador que não está
        // colocando que iniciou a rota").
        'route_alert_hours' => (int) env('KORAFLEX_ROUTE_ALERT_HOURS', 2),

        // Dia em que o KoraFlex passou a valer no galpão (primeira entrega
        // ao entregador registrada: 2026-09-11). Envio que saiu antes disso
        // não tinha como ser bipado, então não pede justificativa.
        'inicio' => env('KORAFLEX_INICIO', '2026-09-11'),
    ],

    /**
     * J3 Flex (MAGMA4 TMS): etiqueta própria da transportadora nas vendas
     * Flex dentro da área dela — ver J3FlexLabel. Desligada por padrão:
     * só liga com J3_ENABLED=true e a chave gerada no painel da J3
     * (Integrações > Token). J3_SELLER_CNPJ só é preciso se a conta da J3
     * tiver mais de uma loja.
     */
    'j3' => [
        'enabled' => (bool) env('J3_ENABLED', false),
        // Pedidos do site da KazaKora com entrega na cidade de São Paulo/SP
        // saem pela J3 com a etiqueta dela (decisão do Lira em 11/12/2026).
        // Cada um vira um pedido pago na J3, por isso tem chave própria.
        'site' => (bool) env('J3_SITE_ENABLED', false),
        // Quanto a J3 cobra da loja (pós-pago) por pedido do site. Entra no
        // custo de frete do pedido e na margem; não é o que o cliente pagou.
        'custo_frete' => (float) env('J3_CUSTO_FRETE', 12.99),
        'api_key' => env('J3_API_KEY'),
        'base_url' => env('J3_BASE_URL', 'https://api.j3tms.com.br'),
        'seller_cnpj' => env('J3_SELLER_CNPJ'),
        // Segredo da URL do webhook de status (/api/j3/webhook/{segredo}),
        // cadastrada na loja da J3 por j3:cadastrar-webhook. A J3 não assina
        // o aviso: o segredo na URL barra chamada de fora e, mesmo assim, o
        // status é sempre relido na API da J3 antes de mudar o pedido.
        'webhook_secret' => env('J3_WEBHOOK_SECRET'),
        'timeout' => (int) env('J3_TIMEOUT', 20),
    ],

    /**
     * Pra onde vão os alertas que não podem esperar alguém abrir uma tela
     * (hoje: venda que o canal tem e não entrou no sistema).
     *
     * Sem ALERT_EMAIL no .env, cai pros e-mails dos admins cadastrados —
     * nunca fica sem destinatário.
     */
    'alerts' => [
        'email' => env('ALERT_EMAIL'),
    ],

    /*
     * Vigia das coletas (loja:vigiar-coletas, 24/11/2026): e-mail quando uma
     * fonte para de chegar e outro quando volta. Ligado só na produção (a
     * homologação tem dados velhos e mandaria alarme falso).
     *
     * Limites em horas. Pedidos: as maiores lacunas normais em 30 dias foram
     * 17 h (TikTok), 19 h (Shopee) e 22 h (Mercado Livre), madrugada; com
     * 12 h o e-mail chegaria toda noite.
     */
    'alerta_coleta_email' => [
        'ativo' => (bool) env('ALERTA_COLETA_EMAIL_ATIVO', parse_url((string) env('APP_URL'), PHP_URL_HOST) === 'kazakora.com'),
        'para' => env('ALERTA_COLETA_EMAIL', 'korashopecom@gmail.com'),
        'horas' => [
            'tiktok_demonstrativo' => (int) env('ALERTA_COLETA_HORAS_TIKTOK_DEMONSTRATIVO', 6),
            'pedidos' => (int) env('ALERTA_COLETA_HORAS_PEDIDOS', 24),
            'amazon_taxas' => (int) env('ALERTA_COLETA_HORAS_AMAZON_TAXAS', 4),
        ],
    ],

    'print_agent' => [
        'token' => env('PRINT_AGENT_TOKEN'),

        // QUAIS MÁQUINAS PODEM PEGAR ETIQUETA (lista separada por vírgula
        // dos agent_id; vazio = qualquer uma, como era antes).
        //
        // Pergunta do usuário em 2026-09-10: "outros agentes rodam em
        // outros pc e notebook, isso pode duplicar impressão?". Duplicar,
        // não — a reivindicação virou atômica hoje, e só uma máquina ganha
        // cada job. Mas quem ganha imprime na PRÓPRIA impressora: um
        // notebook com o agente ligado rouba a etiqueta e ela sai lá (ou
        // não sai), e na bancada isso é idêntico a "a etiqueta não veio".
        //
        // Com a lista preenchida, o servidor só entrega etiqueta pra
        // máquina da loja — instalar o agente em qualquer outro lugar
        // deixa de ter efeito.
        'allowed_agents' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PRINT_AGENT_ALLOWED_IDS', '')),
        ))),

        // Chave liga/desliga da impressão automática de etiqueta.
        //
        // OPCIONAL, e LIGADA quando ausente — o contrário do que valia até
        // 2026-09-08, quando a linha sumir do .env custou meia jornada de
        // loja sem imprimir, calada. Só o valor explícito `off` (ou `false`,
        // ou `0`) desliga. Ver o comentário longo em
        // LabelFetchService::dentroDoCorteAutomatico().
        'auto_print_since' => env('PRINT_AUTO_SINCE'),
    ],

    'correios' => [
        'numero_usuario' => env('CORREIOS_NUMERO_USUARIO'),
        'codigo_acesso' => env('CORREIOS_CODIGO_ACESSO'),
        // Chaves de acesso escopadas por vínculo (ver CorreiosTokenService)
        // — cada uma gerada separadamente no CWS, não é a mesma chave
        // genérica acima.
        'codigo_acesso_contrato' => env('CORREIOS_CODIGO_ACESSO_CONTRATO'),
        'codigo_acesso_cartao_postagem' => env('CORREIOS_CODIGO_ACESSO_CARTAO_POSTAGEM'),
        'contrato' => env('CORREIOS_CONTRATO'),
        'cartao_postagem' => env('CORREIOS_CARTAO_POSTAGEM'),
        'dr' => env('CORREIOS_DR'),
        'token_base_url' => env('CORREIOS_TOKEN_BASE_URL', 'https://api.correios.com.br/token'),
        'api_base_url' => env('CORREIOS_API_BASE_URL', 'https://api.correios.com.br/prepostagem'),
        'preco_base_url' => env('CORREIOS_PRECO_BASE_URL', 'https://api.correios.com.br/preco'),
        'prazo_base_url' => env('CORREIOS_PRAZO_BASE_URL', 'https://api.correios.com.br/prazo'),
        // API de CEP (localidades, distritos e faixas) para a tabela de frete por localidade.
        'cep_base_url' => env('CORREIOS_CEP_BASE_URL', 'https://api.correios.com.br/cep'),
        // Rastreio (SRO): usa o mesmo token do Preço/Prazo; o da pré-postagem
        // é recusado (GTW-012, API 87).
        'rastro_base_url' => env('CORREIOS_RASTRO_BASE_URL', 'https://api.correios.com.br/srorastro'),
    ],

    // Ponte pro TikTok Shop via Bling (pedido explícito 2026-08-31 — integração
    // direta com a API do TikTok Shop segue bloqueada por aprovação de parceiro,
    // ver TikTokShopDriver/CorreiosController). Bling já resolve a autenticação
    // com o TikTok Shop do lado dele (ver ajuda.bling.com.br "Autenticação com o
    // TikTok Shop") — aqui só precisamos de OAuth2 com o Bling em si e consultar
    // pedidos/vendas filtrando pela loja conectada ao TikTok Shop.
    'bling' => [
        'client_id' => env('BLING_CLIENT_ID'),
        'client_secret' => env('BLING_CLIENT_SECRET'),
        'redirect_uri' => env('BLING_REDIRECT_URI'),
        // Achado real 2026-08-31, confirmado no exemplo cURL literal de
        // developer.bling.com.br/aplicativos: authorize fica em
        // www.bling.com.br, mas token/recursos (produtos/pedidos) ficam em
        // api.bling.com.br — NÃO é o mesmo host dos dois lados (ver
        // docblock completo em BlingAuthService sobre esse achado).
        'api_base_url' => env('BLING_API_BASE_URL', 'https://api.bling.com.br/Api/v3'),
        'oauth_base_url' => env('BLING_OAUTH_BASE_URL', 'https://www.bling.com.br/Api/v3'),
        // Canais cuja NF-e é emitida PELO BLING, não por nós (lista
        // separada por vírgula, ex: "tiktok_shop"). Existe por um motivo
        // concreto, achado testando a API em 2026-09-02: o TikTok Shop só
        // libera a etiqueta depois de receber o XML da nota, e o Bling só
        // repassa nota pra loja quando ELE mesmo a gerou a partir do
        // pedido de venda — `POST /nfe` cria nota solta (confirmado ao
        // vivo: ele ignora qualquer referência a pedido no corpo) e
        // nota solta não é repassada. Então, pra esse canal, ou a emissão
        // é do Bling ou o XML sobe na mão no Seller Center.
        //
        // Vazio (padrão) = nada muda: continuamos emitindo tudo. Ligar
        // isto sem ligar a geração automática no Bling deixaria o pedido
        // SEM nota nenhuma — as duas pontas viram juntas.
        // Envia à SEFAZ (POST /nfe/{id}/enviar) a nota que o Bling gerou
        // a partir do pedido. Achado ao vivo 2026-09-02 (nota 26759176098,
        // pedido #1216): a automação do Bling GERA a nota mas NÃO envia —
        // ela fica em situação 1 (pendente), sem chave de acesso e sem
        // XML, e nesse estado o TikTok não recebe nada e a etiqueta não
        // libera. É esta chamada que fecha o ciclo.
        //
        // Desligado por padrão de propósito: emitir NF-e é ato fiscal
        // irreversível (a v3 do Bling não tem endpoint de cancelamento —
        // cancelar exige a tela dele). Ligar só com decisão explícita.
        'auto_send_nfe' => filter_var(env('BLING_AUTO_SEND_NFE', false), FILTER_VALIDATE_BOOLEAN),
        // Natureza "Venda de mercadoria" no Bling (gera 5102/6102). A "a não
        // contribuinte" gera 6108 e o Bling recalcula o CFOP por ela (2026-10-11).
        'natureza_venda_id' => (int) env('BLING_NATUREZA_VENDA_ID', 15110696182),

        // Ids de situação do Bling que significam "pedido já despachado"
        // (lista separada por vírgula). Vazio = nada muda: o TikTok
        // continua entrando só como pago/cancelado. Ver o comentário longo
        // em TikTokShopDriver::mapOrderStatus() sobre por que isto NÃO tem
        // padrão adivinhado — os ids são custom da conta e o token não tem
        // escopo pra ler o nome da situação.
        'situacoes_enviado' => array_values(array_filter(array_map(
            'intval',
            array_filter(array_map('trim', explode(',', (string) env('BLING_SITUACOES_ENVIADO', '')))),
        ))),

        // Loja do Bling conectada à Amazon (ver BlingOrderService::
        // amazonLojaId()) — metadata da conta Bling tem prioridade.
        // 206308488 = loja "KoraMix Shop" da conta real, ligada por padrão
        // (pedido explícito 2026-09-25). BLING_AMAZON_LOJA_ID=0 desliga.
        'amazon_loja_id' => env('BLING_AMAZON_LOJA_ID', 206308488),

        // Loja Magalu no Bling (22/12/2026): o webhook do Bling dispara o
        // import pela API direta da Magalu. BLING_MAGALU_LOJA_ID=0 desliga.
        'magalu_loja_id' => env('BLING_MAGALU_LOJA_ID', 206401010),

        // Postagem da Amazon de volta pro Bling (e dele pra Amazon), assim
        // que a pré-postagem dos Correios sai — ver InformAmazonShipmentToBling.
        // - informar: liga/desliga o envio do rastreio (padrão ligado).
        // - logistica_servico_id: serviço de logística "Correios" cadastrado
        //   no Bling. Com ele, o rastreio vira um objeto de logística
        //   (POST logisticas/objetos); sem ele, vai no volume do pedido
        //   (PUT pedidos/vendas/{id}).
        // - situacao_id: situação do pedido no Bling depois de postado
        //   Padrão 9 = "Atendido" de fábrica do Bling (existe em toda conta,
        //   como o 12 = Cancelado usado em ReadsOrdersFromBling); 0 = não
        //   muda a situação. É a situação "Atendido" que faz a integração do
        //   Bling avisar a Amazon que o pedido foi enviado.
        'amazon_envio' => [
            'informar' => filter_var(env('BLING_AMAZON_INFORMAR_ENVIO', true), FILTER_VALIDATE_BOOLEAN),
            'logistica_servico_id' => env('BLING_AMAZON_LOGISTICA_SERVICO_ID') ? (int) env('BLING_AMAZON_LOGISTICA_SERVICO_ID') : null,
            'situacao_id' => (int) env('BLING_AMAZON_SITUACAO_ENVIADO_ID', 9) ?: null,
        ],

        'invoice_issuer_channels' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('BLING_INVOICE_ISSUER_CHANNELS', '')),
        ))),
    ],

    // API direta da Magalu (16/12/2026). Client criado com o IDM (ID Magalu
    // CLI, github.com/luizalabs/id-magalu-cli): `idm login` e depois
    // `idm client create` com --redirect-uris igual a MAGALU_REDIRECT_URI.
    // Ver App\Services\Magalu\MagaluAuthService.
    'magalu' => [
        'client_id' => env('MAGALU_CLIENT_ID'),
        'client_secret' => env('MAGALU_CLIENT_SECRET'),
        'redirect_uri' => env('MAGALU_REDIRECT_URI', 'https://kazakora.com/api/magalu/callback'),
        'id_base_url' => env('MAGALU_ID_BASE_URL', 'https://id.magalu.com'),
        'api_base_url' => env('MAGALU_API_BASE_URL', 'https://api.magalu.com'),
        'services_base_url' => env('MAGALU_SERVICES_BASE_URL', 'https://services.magalu.com'),
        // Pedidos, entregas, NF-e, etiqueta e chat com o cliente; desde
        // 17/12/2026 também catálogo (SKU, preço e estoque). Se o .env tiver
        // MAGALU_SCOPES, ele precisa listar os de catálogo também.
        'scopes' => env('MAGALU_SCOPES', 'open:order-order-seller:read open:order-delivery-seller:read open:order-delivery-seller:write open:order-invoice-seller:read open:order-logistics-seller:read open:order-logistics-seller:write services:conversations-seller:read services:conversations-seller:write open:portfolio-skus-seller:read open:portfolio-skus-seller:write open:portfolio-prices-seller:read open:portfolio-prices-seller:write open:portfolio-stocks-seller:read open:portfolio-stocks-seller:write'),
        // Escopos sem os quais o card de Integrações pede "Reautorizar".
        // Canal do portfólio (estoque/preço por SKU): o id que a própria API
        // devolve em GET /seller/v1/portfolios/stocks/{sku}.
        'portfolio_channel_id' => env('MAGALU_PORTFOLIO_CHANNEL_ID', '9fe0d853-732b-4e4a-a0b0-cff988ed043d'),
        // Estoque KZ -> Magalu (17/12/2026). Desligado (padrão): só protege,
        // zerou no KZ zera na Magalu e voltou do zero manda o estoque de
        // novo; o resto do número anunciado na Magalu fica como está.
        // Ligado: todo SKU recebe o estoque real do KZ.
        'sync_estoque_real' => (bool) env('MAGALU_SYNC_ESTOQUE_REAL', false),
        // E-mail "Venda NÃO importada (Magalu)" (29/12/2026, Lira: parar).
        // A Magalu saiu do KoraSync e a VPS leva 403 da Magalu; quem cuida
        // dos pedidos é a varredura de casa. Desligado (padrão): a falha
        // fica só no log. Os alertas de ML/Shopee não mudam.
        'alerta_email' => (bool) env('MAGALU_ALERTA_EMAIL', false),
        // Pausa entre chamadas de estoque (rate limit da API).
        'pausa_ms' => (int) env('MAGALU_PAUSA_MS', 250),
        'product_scopes' => ['open:portfolio-skus-seller:read', 'open:portfolio-skus-seller:write', 'open:portfolio-prices-seller:read', 'open:portfolio-prices-seller:write', 'open:portfolio-stocks-seller:read', 'open:portfolio-stocks-seller:write'],
    ],

    // API de Afiliados da Shopee (2026-10-12): única fonte oficial com as
    // vendas de OUTRAS lojas, usada na tela Oportunidades › Shopee. AppID e
    // senha vêm do painel de afiliados (affiliate.shopee.com.br › Open API),
    // não da Open Platform de vendedor abaixo.
    'shopee_afiliados' => [
        'app_id' => env('SHOPEE_AFILIADOS_APP_ID'),
        'secret' => env('SHOPEE_AFILIADOS_SECRET'),
        'url' => env('SHOPEE_AFILIADOS_URL', 'https://open-api.affiliate.shopee.com.br/graphql'),
    ],

    'shopee' => [
        // Credenciais atuais são de teste/sandbox (SHOPEE_TEST_*, confirmado
        // pelo próprio nome) — pareiam com o host test-stable, não o de
        // produção. Trocar pra produção = trocar as 3 envs junto (partner_id
        // e partner_key reais têm valores diferentes dos de teste).
        'partner_id' => env('SHOPEE_TEST_PARTNER_ID', env('SHOPEE_PARTNER_ID')),
        'partner_key' => env('SHOPEE_TEST_PARTNER_KEY', env('SHOPEE_PARTNER_KEY')),
        'redirect_url' => env('SHOPEE_REDIRECT_URL'),
        // URL fixa (não $request->fullUrl()) porque não há TrustProxies
        // configurado — atrás do Nginx do Hostinger, a URL calculada a
        // partir da request poderia vir como http:// em vez de https://,
        // o que quebraria a validação de assinatura do push silenciosamente.
        'push_url' => env('SHOPEE_PUSH_URL'),
        // Chave separada da partner_key acima — a própria Shopee gera uma
        // "Push Partner Key" específica pra assinar/validar notificações de
        // push, distinta da partner_key usada nas chamadas normais de API
        // (confirmado pelo usuário direto no painel deles, não documentado
        // em lugar nenhum que consegui acessar nesta sessão).
        'push_partner_key' => env('SHOPEE_PUSH_PARTNER_KEY'),
        'api_base_url' => env('SHOPEE_API_BASE_URL', 'https://partner.test-stable.shopeemobile.com'),
        // Estratégia Shopee, botão Ação (2026-10-14): pausar, retomar e mudar
        // meta de ROAS de verdade. Desligado = o Cauê só simula e grava o que
        // mandaria. Ligar só com OK do Lira (ADS é dinheiro). Vale também
        // para os botões do diagnóstico no Dashboard (AcoesShopee, inclui preço).
        'ads_escrita' => (bool) env('SHOPEE_ADS_ESCRITA', false),
        // Oferta Relâmpago automática (pedido 2026-10-17): às 22h o
        // shopee:relampago-agendar põe os itens da lista (shopee_relampago_itens)
        // na Relâmpago do dia seguinte (00h a 24h). Desligado = o agendamento
        // das 22h não roda (homolog nunca mexe na loja real). Ligar só com OK do Lira.
        'relampago_automatico' => (bool) env('SHOPEE_RELAMPAGO_AUTOMATICO', false),
        // Mensagem de recuperação de pedido aguardando pagamento (15/12/2026).
        'recuperar_pagamento' => (bool) env('SHOPEE_RECUPERAR_PAGAMENTO', false),
        // Host do LINK de autorização (o vendedor clica e é levado pra lá) —
        // achado real 2026-08-06: a Shopee usa um host REGIONAL específico
        // pra esse link em PRODUÇÃO, diferente do api_base_url usado nas
        // chamadas de API (token/get etc.) — confirmado contra a doc
        // oficial (open.shopee.com/developer-guide/20, tabela "Generating
        // the Authorization Link") E contra DNS de verdade: produção
        // Brasil é open.shopee.com.br (resolve, responde 200). A doc
        // TAMBÉM lista um "sandbox Brasil" (open.sandbox.test-stable.
        // shopee.com.br) que na prática NÃO EXISTE (NXDOMAIN, confirmado)
        // — sandbox não tem infraestrutura regional, é sempre o host
        // global mesmo (open.test-stable.shopee.com, sem "sandbox." antes
        // de "test-stable" — esse SIM resolve e responde 302, bate com o
        // exemplo de link da própria doc, só a tabela de hosts é que tá
        // errada/desatualizada nesse ponto específico). Usar o
        // api_base_url aqui (como o código fazia antes) gera um link que a
        // própria Shopee rejeita — foi exatamente o "endpoint errado" que
        // o suporte deles apontou. Ver ShopeeAuthService::getAuthorizationUrl().
        'auth_base_url' => env('SHOPEE_AUTH_BASE_URL', 'https://open.test-stable.shopee.com'),
        // Liga log de diagnóstico da assinatura (base string, sign, fingerprint
        // da key — nunca a key crua) sem precisar redeploy. Usado pra investigar
        // um "Wrong sign" real da Shopee (2026-08-01) — ver ShopeeAuthService.
        'debug_signing' => (bool) env('SHOPEE_DEBUG_SIGNING', false),
    ],

    'amazon' => [
        // "Identificador de cliente" no console do Login with Amazon (LWA) —
        // usado pra trocar/renovar tokens (api.amazon.com/auth/o2/token).
        // Diferente do "App ID" abaixo, que identifica o app SP-API em si
        // (usado só no link de autorização).
        'lwa_client_id' => env('AMAZON_LWA_CLIENT_ID'),
        'lwa_client_secret' => env('AMAZON_LWA_CLIENT_SECRET'),
        // amzn1.sp.solution.xxx — App ID do app SP-API (Seller Central >
        // Develop Apps), usado como application_id no link de autorização
        // (fluxo OAuth completo, ver AmazonAuthService::getAuthorizationUrl()).
        'app_id' => env('AMAZON_APP_ID'),
        'redirect_uri' => env('AMAZON_REDIRECT_URI'),
        // Apps SP-API privados (não publicados na loja de apps) não
        // precisam do redirect OAuth: o próprio vendedor gera um refresh
        // token direto no Seller Central (Partner Network > Develop Apps >
        // Autorizar) e cola no admin — ver
        // AmazonAuthService::connectWithRefreshToken(). Esse valor aqui é
        // só uma conveniência pra bootstrap via .env (o mesmo token colado
        // manualmente fica persistido em marketplace_accounts depois).
        'bootstrap_refresh_token' => env('AMAZON_REFRESH_TOKEN'),
        'bootstrap_seller_id' => env('AMAZON_SELLER_ID'),
        // Brasil fica na região "NA" pra fins de endpoint da SP-API (mesmo
        // host base de US/CA/MX), apesar do marketplace em si ser regional.
        'marketplace_id' => env('AMAZON_MARKETPLACE_ID', 'A2Q3Y263D00KWC'), // Amazon.com.br
        'region' => env('AMAZON_REGION', 'na'),
        'sandbox' => (bool) env('AMAZON_SANDBOX', true),
        'sp_api_base_url' => env(
            'AMAZON_SP_API_BASE_URL',
            (bool) env('AMAZON_SANDBOX', true)
                ? 'https://sandbox.sellingpartnerapi-na.amazon.com'
                : 'https://sellingpartnerapi-na.amazon.com',
        ),
        // Host do link de autorização (fluxo OAuth completo) — .com.br pra
        // vendedor brasileiro logar direto na conta certa. "version=beta" é
        // exigido enquanto o app estiver em estado "Draft" no Seller
        // Central (self-testing antes de publicar).
        'auth_base_url' => env('AMAZON_AUTH_BASE_URL', 'https://sellercentral.amazon.com.br'),
        'auth_draft_mode' => (bool) env('AMAZON_AUTH_DRAFT_MODE', true),
        // Aviso de pedido em tempo real (Notifications API, evento
        // ORDER_CHANGE): a Amazon publica numa fila SQS da conta AWS da
        // loja e amazon:notificacoes-ouvir lê de lá. Chave IAM só com
        // Receive/Delete nessa fila. Sem fila configurada, nada liga.
        'notificacoes' => [
            'sqs_url' => env('AMAZON_SQS_URL'),
            'sqs_arn' => env('AMAZON_SQS_ARN'),
            'sqs_region' => env('AMAZON_SQS_REGION', 'us-east-1'),
            'sqs_key' => env('AMAZON_SQS_KEY'),
            'sqs_secret' => env('AMAZON_SQS_SECRET'),
        ],
    ],


    'whatsapp' => [
        // API oficial do WhatsApp Cloud API. Tokens reais ficam só no .env/cofre,
        // nunca na tela admin. O painel mostra apenas presença/ausência.
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com/v20.0'),
        'webhook_url' => env('WHATSAPP_WEBHOOK_URL', rtrim((string) env('APP_URL', ''), '/').'/api/webhooks/whatsapp'),

        // Vários números oficiais no mesmo app Meta e no mesmo webhook
        // (2026-10-22: FerraKora ganha número próprio, WABA separada no mesmo
        // portfólio). A loja da conversa sai do metadata.phone_number_id do
        // webhook e a resposta sai SEMPRE pelo número da loja da conversa.
        // KazaKora: campos vazios caem nas chaves de cima (WHATSAPP_*), então
        // o .env atual continua valendo igual. Número sem phone_number_id =
        // desligado. Ver App\Modules\WhatsApp\Support\WhatsAppNumeros.
        'numeros' => [
            'kazakora' => [
                'nome' => 'KazaKora',
                'site' => 'https://kazakora.com',
                'phone_number_id' => null,
                'business_account_id' => null,
                'access_token' => null,
            ],
            'ferrakora' => [
                'nome' => 'FerraKora',
                'site' => env('WHATSAPP_FERRAKORA_SITE', 'https://ferrakora.com'),
                'phone_number_id' => env('WHATSAPP_FERRAKORA_PHONE_NUMBER_ID'),
                'business_account_id' => env('WHATSAPP_FERRAKORA_BUSINESS_ACCOUNT_ID'),
                // Vazio = mesmo token do app (WHATSAPP_ACCESS_TOKEN), se o
                // usuário do sistema tiver acesso às duas WABAs.
                'access_token' => env('WHATSAPP_FERRAKORA_ACCESS_TOKEN'),
                // Templates são da WABA: os da KazaKora não existem na da
                // FerraKora. Vazio = aviso de pedido da FerraKora não sai.
                'templates' => [
                    'pedido_aprovado' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_APROVADO'),
                    'pedido_aprovado_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_APROVADO_IDIOMA', 'pt_BR'),
                    'pedido_aprovado_imagem' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_APROVADO_IMAGEM'),
                    'pedido_enviado' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_ENVIADO'),
                    'pedido_enviado_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_ENVIADO_IDIOMA', 'pt_BR'),
                    'pedido_enviado_imagem' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_ENVIADO_IMAGEM'),
                    'pedido_entregue' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_ENTREGUE'),
                    'pedido_entregue_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_ENTREGUE_IDIOMA', 'pt_BR'),
                    'pedido_entregue_imagem' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_ENTREGUE_IMAGEM'),
                    'pedido_retirada' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_RETIRADA', 'pedido_aguardando_retirada_ferrakora'),
                    'pedido_retirada_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_RETIRADA_IDIOMA', 'pt_BR'),
                    // Carrinho abandonado (2026-11-21), ver o bloco da KazaKora abaixo.
                    'carrinho_lembrete' => env('WHATSAPP_FERRAKORA_TEMPLATE_CARRINHO_LEMBRETE'),
                    'carrinho_lembrete_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_CARRINHO_LEMBRETE_IDIOMA', 'pt_BR'),
                    'carrinho_lembrete_imagem' => env('WHATSAPP_FERRAKORA_TEMPLATE_CARRINHO_LEMBRETE_IMAGEM'),
                    'carrinho_lembrete_imagem_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_CARRINHO_LEMBRETE_IMAGEM_IDIOMA', 'pt_BR'),
                    'carrinho_novidade' => env('WHATSAPP_FERRAKORA_TEMPLATE_CARRINHO_NOVIDADE'),
                    'carrinho_novidade_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_CARRINHO_NOVIDADE_IDIOMA', 'pt_BR'),
                    // Pedido de avaliação pós-entrega (2026-11-23), ver o bloco da KazaKora abaixo.
                    'pedido_avaliacao' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_AVALIACAO'),
                    'pedido_avaliacao_idioma' => env('WHATSAPP_FERRAKORA_TEMPLATE_PEDIDO_AVALIACAO_IDIOMA', 'pt_BR'),
                ],
            ],
        ],

        // Confirmação dos dados do pedido do site (2026-10-17, modelo Always
        // Fit). Mensagem que a loja inicia precisa de template aprovado na
        // Meta; vazio = não envia. Cabeçalho de imagem; corpo {{1}} = primeiro
        // nome, {{2}} = número do pedido, {{3}} = nome, {{4}} = e-mail,
        // {{5}} = endereço; botões de resposta rápida 0 "Tudo Certo" e
        // 1 "Corrigir Informações" (ver SendOrderApprovedWhatsAppJob).
        // Com o template preenchido, a NF-e do pedido do site espera o "Tudo
        // Certo" ou 30 min sem resposta (FaturarPedidoSemResposta). O template
        // confirmacao_pedido_kazakora_v3 traz a frase dos 30 minutos.
        // Falha na coleta financeira da Amazon/TikTok: a Manuela avisa o Lira
        // (2026-10-16, ver AlertaColetaFinanceira). Ligado só no kazakora.com:
        // o homolog também roda com APP_ENV=production e o mesmo WhatsApp, e
        // não pode mandar aviso repetido. Template opcional para
        // fora da janela de 24 h: corpo {{1}} = canal, {{2}} = motivo.
        'alerta_coleta' => [
            'ativo' => (bool) env('ALERTA_COLETA_WHATSAPP', parse_url((string) env('APP_URL'), PHP_URL_HOST) === 'kazakora.com'),
            'para' => env('ALERTA_COLETA_WHATSAPP_PARA', '5511990253050'),
            'template' => env('ALERTA_COLETA_WHATSAPP_TEMPLATE'),
            'template_idioma' => env('ALERTA_COLETA_WHATSAPP_TEMPLATE_IDIOMA', 'pt_BR'),
            'intervalo_minutos' => (int) env('ALERTA_COLETA_WHATSAPP_INTERVALO', 60),
        ],

        'templates' => [
            'pedido_aprovado' => env('WHATSAPP_TEMPLATE_PEDIDO_APROVADO'),
            'pedido_aprovado_idioma' => env('WHATSAPP_TEMPLATE_PEDIDO_APROVADO_IDIOMA', 'pt_BR'),
            // Vazio = imagem da própria loja (public/images/whatsapp).
            'pedido_aprovado_imagem' => env('WHATSAPP_TEMPLATE_PEDIDO_APROVADO_IMAGEM'),
            // Pedido postado nos Correios (loja:acompanhar-rastreio).
            'pedido_enviado' => env('WHATSAPP_TEMPLATE_PEDIDO_ENVIADO'),
            'pedido_enviado_idioma' => env('WHATSAPP_TEMPLATE_PEDIDO_ENVIADO_IDIOMA', 'pt_BR'),
            'pedido_enviado_imagem' => env('WHATSAPP_TEMPLATE_PEDIDO_ENVIADO_IMAGEM'),
            // Pedido entregue pelos Correios (loja:acompanhar-rastreio).
            'pedido_entregue' => env('WHATSAPP_TEMPLATE_PEDIDO_ENTREGUE'),
            'pedido_entregue_idioma' => env('WHATSAPP_TEMPLATE_PEDIDO_ENTREGUE_IDIOMA', 'pt_BR'),
            'pedido_entregue_imagem' => env('WHATSAPP_TEMPLATE_PEDIDO_ENTREGUE_IMAGEM'),
            // Pacote parado na agência dos Correios (loja:avisar-retirada, 2026-11-20).
            'pedido_retirada' => env('WHATSAPP_TEMPLATE_PEDIDO_RETIRADA', 'pedido_aguardando_retirada_kazakora'),
            'pedido_retirada_idioma' => env('WHATSAPP_TEMPLATE_PEDIDO_RETIRADA_IDIOMA', 'pt_BR'),
            // Sequência de carrinho abandonado (2026-11-21, sem desconto,
            // docs/carrinho-abandonado.md). Vazio = o WhatsApp não sai, só o
            // e-mail. Lembrete (1º disparo): corpo {{1}} primeiro nome,
            // {{2}} produto, botão URL dinâmico (sufixo). Novidade (2º ao 6º):
            // cabeçalho imagem do produto, corpo {{1}} nome, {{2}} produto,
            // {{3}} texto da notícia, botão URL dinâmico.
            // Botão "Sair" (28/11/2026): os modelos *_v2 têm a resposta rápida
            // "Sair" depois do botão URL (o URL continua no índice 0). Trocar no
            // .env quando a Meta aprovar: carrinho_lembrete_kazakora_v2,
            // carrinho_novidade_kazakora_v2, recuperacao_carrinho_kazakora_v2
            // (e os _ferrakora_v2 no bloco da FerraKora). Ver ForaDoMarketing.
            'carrinho_lembrete' => env('WHATSAPP_TEMPLATE_CARRINHO_LEMBRETE'),
            'carrinho_lembrete_idioma' => env('WHATSAPP_TEMPLATE_CARRINHO_LEMBRETE_IDIOMA', 'pt_BR'),
            // D+1 com a foto do produto (27/11/2026, Lira: "tá chegando só texto"): modelo
            // aprovado com imagem no topo e botão https://kazakora.com/produtos/{{1}}.
            'carrinho_lembrete_imagem' => env('WHATSAPP_TEMPLATE_CARRINHO_LEMBRETE_IMAGEM', 'recuperacao_carrinho_kazakora'),
            'carrinho_lembrete_imagem_idioma' => env('WHATSAPP_TEMPLATE_CARRINHO_LEMBRETE_IMAGEM_IDIOMA', 'pt_BR'),
            'carrinho_novidade' => env('WHATSAPP_TEMPLATE_CARRINHO_NOVIDADE'),
            'carrinho_novidade_idioma' => env('WHATSAPP_TEMPLATE_CARRINHO_NOVIDADE_IDIOMA', 'pt_BR'),
            // Pedido de avaliação 5 dias depois da entrega (loja:pedir-avaliacao,
            // 2026-11-23). Vazio = só o e-mail. Corpo {{1}} primeiro nome,
            // {{2}} produto; botão URL dinâmico https://kazakora.com/avaliar-pedido/{{1}}.
            'pedido_avaliacao' => env('WHATSAPP_TEMPLATE_PEDIDO_AVALIACAO'),
            'pedido_avaliacao_idioma' => env('WHATSAPP_TEMPLATE_PEDIDO_AVALIACAO_IDIOMA', 'pt_BR'),
            // Cabeçalho do modelo com imagem; vazio = arte do site (PedidoDeAvaliacao::IMAGEM_KAZAKORA).
            'pedido_avaliacao_imagem' => env('WHATSAPP_TEMPLATE_PEDIDO_AVALIACAO_IMAGEM'),
            // Matéria do Caderno KazaKora (28/11/2026): cabeçalho imagem da
            // matéria, corpo {{1}} primeiro nome, {{2}} título, botão URL
            // "Ler matéria" https://kazakora.com/{{1}} (sufixo blog/slug?utm) e
            // resposta rápida "Sair". Aprovado na Meta: blog_materia_sair.
            // Só para campanha manual (Admin > WhatsApp > Campanhas), que pula
            // quem saiu do marketing (ForaDoMarketing).
            'blog_materia' => env('WHATSAPP_TEMPLATE_BLOG_MATERIA'),
            'blog_materia_idioma' => env('WHATSAPP_TEMPLATE_BLOG_MATERIA_IDIOMA', 'pt_BR'),
        ],

        // Opcional e desligado (decisão 2026-10-08: a Manuela fica no Gemini).
        // Se preenchido, a Manuela passa a responder pelo API server
        // OpenAI-compatível do Hermes (POST {url}/chat/completions).
        'manuela_url' => env('MANUELA_AGENT_URL'),
        'manuela_token' => env('MANUELA_AGENT_TOKEN'),
        'manuela_model' => env('MANUELA_AGENT_MODEL', 'hermes-agent'),
        'manuela_timeout' => (int) env('MANUELA_AGENT_TIMEOUT', 60),

        // Segundos que a Manuela espera antes de responder, para uma rajada de
        // mensagens (várias fotos/textos seguidos) virar UMA resposta só.
        'reply_debounce_seconds' => (int) env('WHATSAPP_REPLY_DEBOUNCE_SECONDS', 4),
    ],

    // Gemini da conta do dono: responde como Manuela quando o Hermes não está
    // configurado, e transcreve os áudios do WhatsApp (pedido 2026-10-08).
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // gemini-3.5-flash: testado ao vivo em 2026-10-08, ~2s. O
        // gemini-flash-latest levava 22s e dava 503; o gemini-2.5-flash não
        // está mais liberado pra conta (404).
        'chat_model' => env('GEMINI_CHAT_MODEL', 'gemini-3.5-flash'),
        'audio_model' => env('GEMINI_AUDIO_MODEL', 'gemini-3.5-flash'),
        // Reservas, em ordem, quando os de cima estão sobrecarregados (503).
        'fallback_models' => array_filter(array_map('trim', explode(',', (string) env('GEMINI_FALLBACK_MODELS', 'gemini-flash-latest,gemini-flash-lite-latest')))),
        'retry_delay_ms' => (int) env('GEMINI_RETRY_DELAY_MS', 1500),
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),
        // 20/12/2026 (Lira): notícia do produto no e-mail de carrinho sem Gemini (economia).
        'carrinho_noticia' => (bool) env('CARRINHO_NOTICIA_GEMINI', false),
    ],

    // Pra quem manda o e-mail de fechamento quinzenal do Mercado Envios
    // Flex — pedido explícito 2026-08-10, ver CheckFlexBillingCycle.
    'mercado_livre_flex' => [
        'billing_email' => env('FLEX_BILLING_EMAIL', 'joserobertolira@gmail.com'),
    ],

    // Segredo de assinatura do JWT de login self-service de parceiro de
    // API (POST /api/v1/login) — pedido explícito 2026-08-22. Dedicado, não
    // reaproveita APP_KEY: comprometer esse segredo só forja token de
    // parceiro de API, nunca sessão/cookie da aplicação. Sem valor
    // setado, App\Support\Jwt\ApiPartnerJwt cai pra APP_KEY (funciona,
    // mas perde esse isolamento — defina um valor próprio em produção).
    'api_partner_jwt' => [
        'secret' => env('API_PARTNER_JWT_SECRET'),
    ],

    // Leitura da duração de vídeo (evidências de devolução). Vazio = procura
    // ~/bin/ffprobe e depois o PATH — ver DuracaoDeVideo.
    'ffprobe' => [
        'path' => env('FFPROBE_PATH'),
    ],

    // Mensagens de comprador da Amazon por e-mail (2026-10-25): a SP-API não
    // lê mensagem de comprador. E-mail AUTORIZADO na Seller Central (Permissões
    // de mensagens), lido por IMAP; a resposta sai pelo mailer amazon_mensagens.
    'amazon_mensagens' => [
        'email' => env('AMAZON_MENSAGENS_EMAIL'),
        'nome' => env('AMAZON_MENSAGENS_NOME', 'KazaKora'),
        'imap_host' => env('AMAZON_MENSAGENS_IMAP_HOST'),
        'imap_porta' => (int) env('AMAZON_MENSAGENS_IMAP_PORTA', 993),
        'imap_ssl' => (bool) env('AMAZON_MENSAGENS_IMAP_SSL', true),
        'imap_usuario' => env('AMAZON_MENSAGENS_IMAP_USUARIO'),
        'imap_senha' => env('AMAZON_MENSAGENS_SENHA'),
        'imap_pasta' => env('AMAZON_MENSAGENS_IMAP_PASTA', 'INBOX'),
        'dias_inicio' => (int) env('AMAZON_MENSAGENS_DIAS_INICIO', 7),
    ],

    // TikTok Shop pelo app próprio (2026-10-25), hoje só o chat (Customer
    // Service API, escopo seller.customer_service). Pedidos seguem pelo Bling.
    'tiktok_shop' => [
        'app_key' => env('TIKTOK_SHOP_APP_KEY'),
        'app_secret' => env('TIKTOK_SHOP_APP_SECRET'),
        'service_id' => env('TIKTOK_SHOP_SERVICE_ID'),
        'api_url' => env('TIKTOK_SHOP_API_URL', 'https://open-api.tiktokglobalshop.com'),
        'auth_url' => env('TIKTOK_SHOP_AUTH_URL', 'https://auth.tiktok-shops.com'),
        'authorize_url' => env('TIKTOK_SHOP_AUTHORIZE_URL', 'https://services.tiktokshop.com/open/authorize'),
        'versao_atendimento' => env('TIKTOK_SHOP_VERSAO_ATENDIMENTO', '202309'),
    ],

    // Relatórios do TikTok enviados pelo app de auditoria (2026-10-11).
    'tiktok_reports' => [
        'token' => env('TIKTOK_REPORTS_TOKEN'),
    ],

    // Equipes de agentes (2026-10-20): token do GET /api/equipe/{slug}/instrucoes,
    // lido pelos agentes do Claude Code no PC do Lira.
    'equipe_agentes' => [
        'token' => env('EQUIPE_AGENTES_TOKEN'),
    ],

    // Site FerraKora (2026-10-12): domínios que podem avisar visita em
    // POST /api/ferrakora/visita (lista separada por vírgula, sem www).
    'ferrakora' => [
        'origens' => env('FERRAKORA_ORIGENS', 'ferrakora.devlira.com.br'),
        // Catálogo vindo do KazaKora (2026-10-13): token de quem envia o JSON
        // dos produtos em POST /api/ferrakora/produtos.
        'catalogo_token' => env('FERRAKORA_CATALOGO_TOKEN'),
        // Endereço do site, para o link de nova senha (2026-10-15).
        'url' => env('FERRAKORA_URL', 'https://ferrakora.devlira.com.br'),
    ],

    // Site Beauty Kora (2026-10-12): domínios que podem avisar visita em
    // POST /api/beautykora/visita (lista separada por vírgula, sem www).
    'beautykora' => [
        // Endereço do site nos e-mails dos pedidos da Beauty Kora (MarcaDoEmail).
        'url' => env('BEAUTYKORA_URL', 'https://beautykora.com'),
        'origens' => env('BEAUTYKORA_ORIGENS', 'beautykora.devlira.com.br'),
        // Catálogo vindo do KazaKora (2026-10-12): token de quem envia o JSON
        // dos produtos em POST /api/beautykora/produtos.
        'catalogo_token' => env('BEAUTYKORA_CATALOGO_TOKEN'),
        // Pagamento confirmado (2026-10-12): o checkout do site é o da
        // Hostinger, que não avisa quando o pagamento entra. O comando
        // beautykora:conciliar-pagamentos lê os pedidos pagos pela API da
        // Hostinger (token do hPanel) e marca o pedido daqui como pago.
        // store_id vazio = usa a primeira loja da conta.
        'hostinger' => [
            'token' => env('BEAUTYKORA_HOSTINGER_TOKEN'),
            'store_id' => env('BEAUTYKORA_HOSTINGER_STORE_ID'),
            'url' => env('BEAUTYKORA_HOSTINGER_URL', 'https://developers.hostinger.com'),
        ],
        // Vitrine pública da loja (a mesma que o site lê): de onde vêm nome,
        // descrição e fotos para o conteúdo da página de produto (Gemini).
        'vitrine' => [
            'url' => env('BEAUTYKORA_VITRINE_URL', 'https://api-ecommerce.hostinger.com'),
            'store_id' => env('BEAUTYKORA_VITRINE_STORE_ID', 'scha_01M3XE5B6MA98E0B2VRS6DK2CK'),
        ],
    ],

    // Kalodata (dados do TikTok Shop: ranking e detalhe de categoria, loja,
    // criador, produto, vídeo e live). Cobrança por crédito: cache das
    // respostas e teto diário de chamadas reais protegem o saldo. Ver
    // docs/kalodata-api.md e App\Services\Kalodata\KalodataService.
    'kalodata' => [
        'api_key' => env('KALODATA_API_KEY'),
        'base_url' => env('KALODATA_BASE_URL', 'https://www.kalodata.com/openapi/v1'),
        'regiao' => env('KALODATA_REGIAO', 'BR'),
        'cache_horas' => (int) env('KALODATA_CACHE_HORAS', 24),
        'teto_diario' => (int) env('KALODATA_TETO_DIARIO', 20),
        'timeout' => (int) env('KALODATA_TIMEOUT', 30),
        'tentativas' => (int) env('KALODATA_TENTATIVAS', 3),
        // Espera entre tentativas quando o Kalodata responde code 2000 (multiplica pela tentativa).
        'espera_ms' => (int) env('KALODATA_ESPERA_MS', 500),
        // Páginas de 100 produtos que o Radar busca por dia (1 chamada cada).
        'radar_paginas' => (int) env('KALODATA_RADAR_PAGINAS', 10),
    ],

    // Meta ADS (2026-10-12): campanhas montadas no admin e enviadas pela
    // Marketing API (MetaAdsService). access_token = token de usuário do
    // sistema do Business Manager; ad_account_id no formato act_123. Sem
    // token ou conta a tela mostra "Meta não configurado".
    'meta_ads' => [
        'access_token' => env('META_ADS_ACCESS_TOKEN'),
        'ad_account_id' => env('META_ADS_AD_ACCOUNT_ID'),
        'page_id' => env('META_ADS_PAGE_ID'),
        'instagram_actor_id' => env('META_ADS_INSTAGRAM_ACTOR_ID'),
        'pixel_id' => env('META_ADS_PIXEL_ID'),
        'graph_url' => env('META_ADS_GRAPH_URL', 'https://graph.facebook.com/v23.0'),
        // Conta de anúncios da FerraKora (painel por loja, 2026-11-11), lida
        // com o MESMO access_token. Só leitura. Vazio = a tela de campanhas
        // mostra só a KazaKora.
        'ferrakora_ad_account_id' => env('FERRAKORA_META_ADS_AD_ACCOUNT_ID'),
        // Endereço público da loja usado nos links e imagens do anúncio.
        // Fixo (sem env) de propósito: nem o homolog pode gerar anúncio
        // apontando para devlira ou kazakora.com.br.
        'site_url' => 'https://kazakora.com',
    ],

    // Tag do Google Ads na loja (2026-11-19, App\Support\GoogleAds e
    // Shared/tagGoogle.js): conversão "Compra" no pedido pago, com valor e
    // número do pedido. Só carrega depois do aceite de cookies. Sem ID ou sem
    // rótulo nada carrega. conversion_id no formato AW-123456789; o rótulo é o
    // da ação de conversão (Metas > Conversões > Compra > Configuração da tag).
    // enhanced_conversions manda e-mail e celular com hash SHA-256 junto da
    // compra (Conversões otimizadas); só ligar depois de aceitar os termos de
    // dados do cliente na conta do Google Ads.
    'google_ads_tag' => [
        'conversion_id' => env('GOOGLE_ADS_CONVERSION_ID'),
        'purchase_label' => env('GOOGLE_ADS_PURCHASE_LABEL'),
        'enhanced_conversions' => (bool) env('GOOGLE_ADS_ENHANCED_CONVERSIONS', false),
    ],

    // API de Conversões da Meta (pedido 2026-10-18, App\Services\Meta\ConversoesMeta):
    // AddToCart e Purchase saem também do servidor, com o mesmo event_id do
    // Pixel (a Meta desduplica). Desligado por padrão: o homolog usa o mesmo
    // pixel da loja e não pode mandar evento de verdade. Token: o gerado no
    // Gerenciador de Eventos (Configurações do pixel); vazio = usa o
    // META_ADS_ACCESS_TOKEN. test_event_code manda só para "Eventos de teste".
    'meta_capi' => [
        'enabled' => filter_var(env('META_CAPI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'access_token' => env('META_CAPI_ACCESS_TOKEN') ?: env('META_ADS_ACCESS_TOKEN'),
        'test_event_code' => env('META_CAPI_TEST_EVENT_CODE'),

        // Pixel próprio de cada outro site (FerraKora, pedido do Lira
        // 2026-10-28): ID que o site carrega (GET /api/ferrakora/pixel-meta)
        // e Purchase do servidor com a chave gerada no Gerenciador de Eventos
        // desse pixel. Sem ID = sem pixel; sem chave ou desligado = só o do
        // navegador. Ligado à parte do da loja: o homolog pode testar o
        // FerraKora com test_event_code sem mexer no da KazaKora.
        'sites' => [
            'ferrakora' => [
                'pixel_id' => env('FERRAKORA_META_PIXEL_ID'),
                'enabled' => filter_var(env('FERRAKORA_META_CAPI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
                'access_token' => env('FERRAKORA_META_CAPI_ACCESS_TOKEN'),
                'test_event_code' => env('FERRAKORA_META_CAPI_TEST_EVENT_CODE'),
                'site_url' => env('FERRAKORA_SITE_URL', 'https://ferrakora.com'),
            ],
        ],
    ],

    // Relatórios de pagamento da Amazon enviados pelo agente (2026-10-12).
    // Sem AMAZON_REPORTS_TOKEN usa o mesmo token do agente do TikTok (os dois
    // rodam no mesmo PC da operação).
    'amazon_reports' => [
        'token' => env('AMAZON_REPORTS_TOKEN', env('TIKTOK_REPORTS_TOKEN')),
    ],

    // Web Push dos apps de vendas KazaKora e FerraKora (2026-11-19).
    // Gerar: php artisan push:gerar-chaves-vapid. Subject = mailto do suporte.
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:korashopecom@gmail.com'),
        // Endereço do painel: ícones e página dos apps saem de lá.
        'painel_url' => env('PAINEL_URL', 'https://painel.kazakora.com'),
        // Sites dos apps de vendas (2026-11-19): ícones do aviso e origem do CORS.
        'apps' => [
            'kazakora' => env('APP_VENDAS_KAZAKORA_URL', 'https://app.kazakora.com'),
            'ferrakora' => env('APP_VENDAS_FERRAKORA_URL', 'https://app.ferrakora.com'),
        ],
    ],


    // Upsell do PlayKora (29/12/2026): pedido do carregador pago com origem
    // PlayKora vira webhook assinado (AvisarPlayKoraUpsellJob).
    'playkora' => [
        'upsell_token' => env('PLAYKORA_UPSELL_TOKEN'),
        'upsell_webhook_url' => env('PLAYKORA_UPSELL_WEBHOOK_URL', 'https://api.playkora.tech/api/webhooks/kazakora-upsell'),
        'upsell_produto_id' => (int) env('PLAYKORA_UPSELL_PRODUTO_ID', 220),
    ],

    // Vids (Máquina de Criativos, 2026-11-20): envia os vídeos prontos para a
    // Validação de criativos por /api/vids/* (AuthenticateVids).
    'vids' => [
        'token' => env('VIDS_TOKEN'),
        'usuario_id' => env('VIDS_USUARIO_ID'),
    ],

    // Arquivos (Bunny) no admin (Lira, 15/12/2026): zona de armazenamento
    // genesis-media em São Paulo. A senha (AccessKey) da zona fica só no .env;
    // a de leitura é opcional e, se existir, é usada para listar e baixar.
    'bunny' => [
        'host' => env('BUNNY_STORAGE_HOST') ?: 'br.storage.bunnycdn.com',
        'zone' => env('BUNNY_STORAGE_ZONE') ?: 'genesis-media',
        'password' => env('BUNNY_STORAGE_PASSWORD'),
        'readonly_password' => env('BUNNY_STORAGE_READONLY_PASSWORD'),
    ],


    // Montar oferta low ticket (2026-12-21): o admin lê o catálogo do korachekout (só leitura, outro
    // sistema no mesmo servidor) e confere páginas de vendas nossas. Só estes domínios são baixados.
    'korachekout' => [
        'caminho' => env('KORACHEKOUT_PATH', '/var/www/korachekout'),
        'paginas_permitidas' => array_filter(array_map('trim', explode(',', (string) env('RADAR_PAGINAS_PERMITIDAS', 'digitalmktseller.com,korachekout.com,kazakora.com')))),
        // Cotação usada só para mostrar o corte da campanha em reais (3 × preço de entrada).
        'cotacao_usd_brl' => (float) env('RADAR_COTACAO_USD_BRL', 5.6),
    ],
];
