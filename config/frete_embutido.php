<?php

/*
| Frete embutido no preço (pedido do Lira em 2026-10-12): a loja dá frete
| grátis para todo o Brasil e o preço que o cliente vê já tem o frete mais
| barato dos Correios (contrato) para a região dele somado.
|
| Região do cliente, nesta ordem: CEP que ele digitou (endereço do checkout ou
| campo de CEP do produto) → estado pelo IP (cabeçalhos de localização da
| Cloudflare) → sem região: soma o valor de segurança abaixo.
|
| TURBO: fora da entrega FULL, quando o SEDEX chega antes do PAC, o checkout
| oferece a diferença como opção paga.
*/

return [
    'ativo' => env('FRETE_EMBUTIDO_ATIVO', true),

    // Sem região ou com a API dos Correios fora do ar.
    'fallback_pac' => 30.0,
    'fallback_sedex' => 60.0,

    // Faixas de peso tarifável (gramas) cotadas por destino. Cada produto usa
    // a primeira faixa que comporta o peso dele.
    'faixas_g' => [300, 500, 1000, 2000, 3000, 5000, 7000, 10000, 15000, 20000, 30000],

    // TURBO acima disto não aparece no checkout (pedido do Lira em 2026-10-12).
    'turbo_max' => 60.0,
    // TURBO pelo preço de verdade (pedido #5543, 11/12/2026): cotação da tabela por
    // localidade mais velha que isto (dias) é cotada de novo, ao vivo, para o pacote
    // real do carrinho (TurboAoVivo); 0 = sempre ao vivo. A cotação ao vivo fica em
    // cache por turbo_cache_minutos. Com a API fora do ar o TURBO cobra o maior entre
    // fallback_sedex e o SEDEX salvo, menos o frete no preço (nunca menos que isso).
    'turbo_validade_dias' => (int) env('FRETE_TURBO_VALIDADE_DIAS', 3),
    'turbo_cache_minutos' => (int) env('FRETE_TURBO_CACHE_MINUTOS', 30),
    // Linha da frete_tabela mais velha que isto (dias) volta para a fila da cotação
    // semanal (frete:tabela-localidades --sem-importar, segunda 03:30). Era 25 dias com
    // o agendamento mensal: a tabela de 09/11 passou pelo dia 1º/12 sem ser cotada.
    'tabela_validade_dias' => (int) env('FRETE_TABELA_VALIDADE_DIAS', 6),
    // Diferença de frete no checkout (pedido do Lira 07/12/2026): desligada. A Entrega
    // Normal é sempre grátis, mesmo quando o CEP de entrega pede um frete maior que o
    // que está no preço; só a Entrega Expressa é cobrada. true volta a cobrar.
    'cobrar_diferenca' => (bool) env('FRETE_COBRAR_DIFERENCA', false),

    // Teto do frete somado ao preço (pedido do Lira em 2026-11-10): acima
    // disto a loja paga a diferença, mas só até sobrar a margem mínima (% do
    // preço, depois de imposto, taxa do pagamento, frete real e insumos).
    // 0 desliga. teto_fora: categorias de caixa que não ganham teto.
    'teto_embutido' => (float) env('FRETE_EMBUTIDO_TETO', 30),
    'teto_margem_minima' => (float) env('FRETE_EMBUTIDO_TETO_MARGEM', 10),
    'teto_taxa_pagamento' => 5.0,
    'teto_insumos' => 2.0,
    'teto_fora' => [],

    // Piso (pedido do Lira em 2026-11-10): onde o frete real deixaria a venda
    // no prejuízo, o frete somado sobe até a mesma margem mínima do teto.
    'piso_margem' => (bool) env('FRETE_EMBUTIDO_PISO', true),

    // Produto com cupom só dele valendo (BLACKFRIDAY30 do massageador, pedido do
    // Lira em 2026-11-12): teto e piso fazem a conta no preço com o cupom, com
    // esta margem mínima (% do preço). 0 = só onde daria prejuízo (Norte, MA, AL, TO).
    'piso_margem_com_cupom' => (float) env('FRETE_EMBUTIDO_PISO_CUPOM', 0),

    // Trava do frete (pedido do Lira em 2026-10-24): depois que o visitante
    // calcula o frete de um produto (CEP na página do produto ou no checkout),
    // o valor fica guardado pelo IP e pela hash do aparelho. Voltando ao site
    // dentro deste prazo, o frete daquele produto para aquele CEP não sobe
    // (se cair, ele paga o menor). 0 desliga.
    'trava_dias' => (int) env('FRETE_TRAVA_DIAS', 30),
    'trava_cookie' => 'kz_aparelho',

    // Preço fixo na navegação (pedido do Lira em 2026-10-25): o frete somado
    // na primeira tela em que o visitante viu o produto (CEP digitado ou
    // estado pelo IP) vale até o pagamento, mesmo trocando o CEP. A loja paga
    // a diferença do frete real. false volta ao frete do CEP atual.
    'fixo_na_navegacao' => (bool) env('FRETE_FIXO_NAVEGACAO', true),

    // Tabela de entrega da página do produto (pedido do Lira em 2026-10-23):
    // "em até (prazo dos Correios + folga) dias úteis (mas geralmente chega
    // no prazo dos Correios)". Sem prazo dos Correios, vale o padrão.
    'folga_dias' => 2,
    'prazo_padrao_dias' => 7,

    // Checkout dos outros sites (Beauty Kora, pedido do Lira em 2026-10-14):
    // além dos Correios do contrato, as opções destas transportadoras no
    // Melhor Envio, cobrando só o que passar do frete já embutido no preço.
    // Loggi desligada de vez (Lira 01/12/2026: atrasos, caso do pedido #4345). Vazio = só Correios.
    'transportadoras_melhor_envio' => [],

    // Caixa cotada no Melhor Envio (C x L x A, cm); o peso é o tarifável somado.
    'caixa_cm' => [16, 11, 5],

    // Produto sem peso no cadastro fiscal.
    'peso_padrao_g' => 1000,

    // CEP escolhido pelo cliente (cookie necessário: serve ao cálculo do
    // frete que ele pediu; ver docs/privacidade-e-cookies.md).
    'cookie' => 'kazakora_cep',

    // Produtos com preço fixo na tela (pedido do Lira em 2026-10-25): o card,
    // a página, o carrinho e o checkout mostram o preço do cadastro, sem frete
    // somado, para qualquer CEP. A loja paga o frete da caixa. O 262
    // (parafusadeira leve 18V) saiu em 2026-11-10, pedido do Lira: a R$ 108,75
    // fixos ela perdia R$ 5,73 no CE e R$ 27,87 no AM; agora segue o frete da
    // região com teto e piso de margem, como os outros.
    // 620 = Livro Falante e seus kits (variações 621 e 622), pedido do Lira
    // 25/11/2026: preço fixo 167,99 / 229,99 / 301,99 para qualquer CEP.
    // 653 = Blocos Magnéticos de Montar e seus kits (variações 654 e 655), pedido
    // do Lira 28/11/2026: preço fixo para qualquer CEP (o fornecedor entrega de graça).
    // 515 = Travesseiro Cervical Borboleta e o kit 2 (516), pedido do Lira 06/12/2026: preço do
    // anúncio (198,98 / Pix 179,08; Kit Casal 339,90 / Pix 305,91 desde 07/12) igual em qualquer CEP.
    // 18 = Mini Power Bank 10000mAh e as cores (17, 19, 136), pedido do Lira 06/12/2026: sem frete
    // por região; o Normal é grátis em qualquer CEP e só a Entrega Expressa é cobrada.
    'produtos_sem_frete' => [620, 653, 515, 18],

    // Preço fixo pelo SKU em todos os sites (KazaKora e FerraKora), pedido do Lira
    // 26/11/2026: kits B e C da escada do Compressor 4 em 1 com o "de/por" aprovado
    // (629,00/297,90 e 1.299,00/730,00) em qualquer CEP. A loja paga o frete da caixa.
    // 344-BOMBAAR-4EM1 = o próprio Compressor 4 em 1 (413), pedido do Lira 26/11/2026 ao
    // desfazer as 3 opções: "de R$ 435,52 por R$ 297,00" fixo em qualquer CEP, nas duas lojas.
    // BRI-CAN-3D-0001/0002 = Canetas Mágicas 3D (1 kit e 2 kits), pedido do Lira 02/12/2026:
    // 99,90 e 169,90 fixos em qualquer CEP, iguais ao carrossel da página. Vai pelo SKU porque
    // o id do produto é outro no homolog e na produção.
    // BRI-CAN-3D-0003 = kit de 6 canetas a R$ 59,90 (pedido do Lira 09/12/2026).
    'skus_preco_fixo' => ['FK-KIT-COMPRESSOR-REPARO-CATRACA', 'FK-KIT-MACACO-ELET-5T', '344-BOMBAAR-4EM1', 'BRI-CAN-3D-0001', 'BRI-CAN-3D-0002', 'BRI-CAN-3D-0003'],
];
