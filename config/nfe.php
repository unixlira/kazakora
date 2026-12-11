<?php

return [
    // 1 = produção, 2 = homologação — sempre homologação até validar tudo.
    'ambiente' => env('NFE_AMBIENTE', 'homologacao'),

    // Certificado digital A1 (.pfx) é enviado pelo admin em /admin/empresa e
    // guardado no disco "local" (storage/app/private) via Company::certificate_path
    // — ver App\Services\NFe\NFeCertificateService. Não fica mais em .env.

    'serie' => (int) env('NFE_SERIE', 1),

    // Piso do próximo número de NF-e — InvoiceService::createPendingInvoice()
    // usa max(local, este valor) + 1. Achado real 2026-08-06: mesmo numa
    // série nova (2), números baixos (1, 2) já existiam na SEFAZ de
    // produção com data de julho/2026 — bem provável de testes reais
    // deste próprio projeto em sessões anteriores que nunca deixaram
    // registro local (Invoice nunca chegou a ser criada, ou foi apagada).
    // Sem nenhum jeito confiável de descobrir o número exato sem consultar
    // a distribuição DFe da SEFAZ (não implementado), pulamos pra uma
    // faixa bem mais alta em vez de continuar testando 1 a 1 contra
    // produção. Ajustar aqui de novo se colidir outra vez.
    'numero_inicial' => (int) env('NFE_NUMERO_INICIAL', 0),

    // Código Numérico da UF do emitente (SP = 35), usado na chave de acesso.
    'cuf' => (int) env('NFE_CUF', 35),

    // Cancelamento em SP (orientação do contador, 2026-10-08): até 24h da
    // autorização é normal; depois disso a SEFAZ-SP ainda aceita até 480h,
    // desde que a mercadoria não tenha circulado, mas cabe multa (RICMS-SP
    // art. 527, IV, z1): 1% do valor da nota, mínimo de 6 UFESPs. Passou de
    // 480h, só com nota de devolução.
    'cancelamento_horas' => (int) env('NFE_CANCELAMENTO_HORAS', 24),
    'cancelamento_extemporaneo_horas' => (int) env('NFE_CANCELAMENTO_EXTEMPORANEO_HORAS', 480),
    // Folga antes das 24h: o nfe:cancelar-pedidos-cancelados só cancela nota
    // autorizada há menos de (24h − folga), para a SEFAZ nunca receber o
    // pedido já fora do prazo (aí vira cancelamento com multa).
    'cancelamento_auto_folga_minutos' => 30,

    // Pedidos "cancelados" no sistema em que a venda valeu (Lira, 2026-10-19):
    // Shopee #2429 concluída e paga, #1942 extravio indenizado; ML #1290 e
    // #2287 com estorno coberto pelo ML. Nem cancelamento nem devolução
    // automática mexem na nota deles.
    'vendas_que_valeram' => [2429, 1942, 1290, 2287],

    // O homolog tem o certificado e o ambiente de produção da SEFAZ e uma
    // cópia dos pedidos: cancelamento e devolução AUTOMÁTICOS só agem no
    // servidor cujo APP_URL tem este host (2026-10-26).
    'automatico_host' => 'kazakora.com',
    // Só reserva: o valor de cada ano fica na tabela ufesp_valores, atualizada
    // sozinha pelo fiscal:atualizar-ufesp (ver UfespService).
    'ufesp' => (float) env('NFE_UFESP', 38.42),

    // Contingência SVC-AN (11/12/2026, ver NFeContingenciaService): entra
    // sozinha depois de `falhas_para_ativar` falhas seguidas de comunicação
    // com a SEFAZ-SP ao longo de pelo menos `janela_minutos`, se a SVC-AN
    // responder 107. Sai sozinha quando a SEFAZ-SP voltar a responder 107.
    'contingencia' => [
        'automatica' => (bool) env('NFE_CONTINGENCIA_AUTOMATICA', true),
        'falhas_para_ativar' => (int) env('NFE_CONTINGENCIA_FALHAS', 3),
        'janela_minutos' => (int) env('NFE_CONTINGENCIA_JANELA_MINUTOS', 10),
    ],

    // Quem recebe o fechamento fiscal do mês, todo dia 1º (vírgula separa
    // mais de um). Vazio = os usuários admin.
    'fechamento_email' => env('NFE_FECHAMENTO_EMAIL'),
];
