<?php

/*
 * Presentes por idade que a Manuela oferece quando o cliente pede presente
 * para uma criança/adolescente (pedido do Lira em 14/12/2026, conversa da
 * Onira: ela pediu algo para o neto de 12 anos e a Manuela só disse que o
 * livro "fica infantil", sem oferecer nada).
 *
 * Ordem = ordem de indicação (o primeiro é o "mais indicado").
 * IDs de produtos do site da KazaKora; só entram os ativos e com estoque.
 */
return [
    'faixas' => [
        ['de' => 10, 'ate' => 120, 'produtos' => [
            249, // Video Game Portátil Retrô 6,5" com 10.000 jogos
            119, // Pistola de Água Elétrica com LED e Sons
            192, // Trator Pá Carregadeira de Controle Remoto
            18,  // Power Bank 10000mAh de Bolso (acompanha para onde for)
        ]],
    ],
];
