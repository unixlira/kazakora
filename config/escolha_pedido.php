<?php

/*
 * Escolha do cliente depois do pagamento (pedido do Lira 06/12/2026): produto
 * que sai em versões que a loja não cadastra como variação (ex.: o Mini Power
 * Bank vai com conector iPhone/Lightning ou Tipo C) pergunta ao cliente pelo
 * WhatsApp, junto com a conferência do endereço. A resposta fica no pedido e
 * aparece no KoraSync e no admin; sem resposta em "horas_sem_resposta", a
 * equipe recebe um alerta no sino.
 *
 * Cada grupo vale para os produtos listados (id do produto pai OU da
 * variação; o pai já cobre todas as cores). O modelo da Meta tem dois
 * botões de opção ("Opção 1" e "Opção 2"), então cada grupo tem exatamente
 * 2 opções. Os "termos" servem para entender a resposta digitada (sem
 * acento, minúsculo, palavra inteira); "exatos" só valem quando a mensagem
 * inteira é aquilo (ex.: "c").
 */
return [
    'horas_sem_resposta' => (int) env('ESCOLHA_PEDIDO_HORAS_SEM_RESPOSTA', 12),

    // Mensagem digitada até tantos dias depois da pergunta ainda vale como resposta.
    'dias_resposta_texto' => (int) env('ESCOLHA_PEDIDO_DIAS_RESPOSTA_TEXTO', 10),

    'grupos' => [
        'conector' => [
            'titulo' => 'Conector',
            'produto' => 'Mini Power Bank 10000mAh',
            // Vai no {{pergunta}} do modelo: "... sobre o {{produto}}: {{pergunta}}".
            'pergunta' => 'qual conector você quer no seu carregador?',
            // Só na mensagem de "não entendi".
            'dica' => 'Do iPhone 15 em diante a entrada é Tipo C; até o iPhone 14 é Lightning.',
            'produtos' => array_values(array_filter(array_map('intval', explode(',', (string) env('ESCOLHA_CONECTOR_PRODUTOS', '18'))))),
            'opcoes' => [
                'lightning' => [
                    'rotulo' => 'iPhone (Lightning)',
                    'termos' => ['iphone', 'ifone', 'iphon', 'ipone', 'aiphone', 'lightning', 'lighting', 'ligthning', 'lightining', 'laitinin', 'apple', 'ios'],
                    'exatos' => ['1', 'opcao 1', 'a 1', 'numero 1'],
                ],
                'tipo_c' => [
                    'rotulo' => 'Tipo C',
                    'termos' => ['tipo c', 'tipoc', 'type c', 'typec', 'usb c', 'usbc', 'entrada c', 'android', 'samsung', 'motorola', 'xiaomi', 'redmi', 'poco', 'realme'],
                    'exatos' => ['2', 'opcao 2', 'a 2', 'numero 2', 'c'],
                ],
            ],
            // Resposta com isto não é decidida sozinha: o iPhone 15+ é Tipo C.
            'ambiguos' => ['iphone 15', 'iphone 16', 'iphone 17', 'iphone 18', 'ifone 15', 'ifone 16', 'ifone 17'],
        ],
    ],
];
