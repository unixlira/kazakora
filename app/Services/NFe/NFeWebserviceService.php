<?php

namespace App\Services\NFe;

use NFePHP\Common\Certificate;
use NFePHP\NFe\Tools;

/**
 * Etapas 2 e 3 do plano: assinatura + comunicação com o webservice da SEFAZ.
 * Toda a mecânica de assinatura (C14N + SHA-1/SHA-256 conforme NT vigente) e
 * SOAP fica dentro do NFePHP\NFe\Tools — não reimplementamos nada disso na
 * mão, só orquestramos. IMPORTANTE: nada aqui foi testado de verdade contra
 * a SEFAZ, porque não existe certificado A1 configurado neste projeto — ver
 * NFeCertificateService::isConfigured(). O código está pronto pra funcionar
 * assim que o certificado existir.
 */
class NFeWebserviceService
{
    public function __construct(
        private readonly NFeToolsFactory $toolsFactory,
        private readonly NFeContingenciaService $contingencia,
    ) {
    }

    public function sign(string $xml, Certificate $certificate): string
    {
        return $this->toolsFactory->make($certificate)->signNFe($xml);
    }

    /**
     * Envia o lote (1 nota por lote, síncrono) e já retorna o protocolo de
     * autorização/rejeição — sefazEnviaLote com $indSinc=1 espera a resposta
     * na mesma chamada em vez de precisar consultar o recibo depois.
     */
    public function enviarESincronizar(string $xmlAssinado, int $idLote, Certificate $certificate): string
    {
        return $this->enviar($xmlAssinado, $idLote, $certificate)['response'];
    }

    /**
     * Igual enviarESincronizar(), devolvendo também o XML que foi de fato
     * enviado. Nota com tpEmis 6 vai para a SVC-AN; nesse modo a sped-nfe
     * reassina o XML antes de mandar, e é esse que tem de ficar guardado
     * (o protocolo confere o digest dele).
     *
     * Falha de comunicação com a SEFAZ-SP (ou cStat 108/109) conta para a
     * ativação automática da contingência; qualquer outra resposta zera.
     *
     * @return array{response: string, xml: string}
     */
    public function enviar(string $xmlAssinado, int $idLote, Certificate $certificate): array
    {
        $contingencia = NFeContingenciaService::contingenciaDoXml($xmlAssinado);
        $tools = $this->toolsFactory->make($certificate, $contingencia);
        $enviados = [];

        try {
            $response = $tools->sefazEnviaLote([$xmlAssinado], (string) $idLote, 1, false, $enviados);
        } catch (\Throwable $e) {
            if ($contingencia === null && NFeContingenciaService::eIndisponibilidade($e)) {
                rescue(fn () => $this->contingencia->registrarFalhaSp($e->getMessage()), report: false);
            }

            throw $e;
        }

        if ($contingencia === null) {
            $cStat = preg_match('/<cStat>(\d+)<\/cStat>/', $response, $m) ? $m[1] : '';
            rescue(fn () => NFeContingenciaService::cStatDeIndisponibilidade($cStat)
                ? $this->contingencia->registrarFalhaSp("cStat {$cStat}")
                : $this->contingencia->registrarSucessoSp(), report: false);
        }

        return ['response' => $response, 'xml' => $enviados[0] ?? $xmlAssinado];
    }

    public function consultarRecibo(string $recibo, Certificate $certificate): string
    {
        return $this->toolsFactory->make($certificate)->sefazConsultaRecibo($recibo);
    }

    public function consultarStatusServico(Certificate $certificate): string
    {
        return $this->toolsFactory->make($certificate)->sefazStatus();
    }

    /**
     * Consulta direta por chave — usado pra reconstruir o nfeProc (NFe +
     * protocolo) de uma nota já autorizada quando não guardamos a resposta
     * original da SEFAZ (achado real 2026-08-07, corrigindo pra sempre
     * guardar o nfeProc daqui pra frente em signAndSend()).
     */
    public function consultarChave(string $chave, Certificate $certificate): string
    {
        // Chave de nota emitida em SVC-AN (tpEmis 6) é consultada na SVC-AN.
        return $this->toolsFactory->make($certificate, NFeContingenciaService::contingenciaDaChave($chave))->sefazConsultaChave($chave);
    }

    /**
     * Etapa 5: evento de cancelamento (RecepcaoEvento4). sped-nfe expõe um
     * wrapper dedicado (sefazCancela) em cima do sefazEvento genérico.
     */
    public function cancelar(string $chave, string $justificativa, string $protocoloAutorizacao, Certificate $certificate): string
    {
        return $this->cancelarComEvento($chave, $justificativa, $protocoloAutorizacao, $certificate)['response'];
    }

    /**
     * Igual cancelar(), devolvendo também o evento enviado: os dois juntos
     * viram o procEventoNFe, o "arquivo de cancelamento" que o contador
     * pede (2026-10-08).
     *
     * @return array{request: string, response: string}
     */
    public function cancelarComEvento(string $chave, string $justificativa, string $protocoloAutorizacao, Certificate $certificate): array
    {
        // Nota autorizada em SVC-AN: o evento vai para a SVC-AN enquanto a
        // contingência estiver ativa; depois, para a SEFAZ-SP.
        $tools = $this->toolsFactory->make($certificate, $this->contingencia->ativa() ? NFeContingenciaService::contingenciaDaChave($chave) : null);
        $response = $tools->sefazCancela($chave, $justificativa, $protocoloAutorizacao);

        return ['request' => (string) $tools->lastRequest, 'response' => $response];
    }

    /**
     * Inutilização de uma faixa de números (NfeInutilizacao4): avisa a SEFAZ
     * que esses números nunca vão virar nota. Devolve o pedido e a resposta,
     * que juntos formam o procInutNFe que o contador guarda.
     *
     * @return array{request: string, response: string}
     */
    public function inutilizar(int $serie, int $numeroInicial, int $numeroFinal, string $justificativa, Certificate $certificate): array
    {
        $tools = $this->toolsFactory->make($certificate);
        $response = $tools->sefazInutiliza($serie, $numeroInicial, $numeroFinal, $justificativa);

        return ['request' => (string) $tools->lastRequest, 'response' => $response];
    }
}
