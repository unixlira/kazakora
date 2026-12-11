<?php

namespace App\Services\NFe;

use App\Modules\Fiscal\Models\Company;
use NFePHP\NFe\Factories\Contingency;
use SimpleXMLElement;

/**
 * Status do serviço de autorização (NfeStatusServico4): o da SEFAZ do
 * emitente (SP) e o da SVC-AN. cStat 107 = "Serviço em Operação".
 * Testado à mão em produção em 11/12/2026 com a SEFAZ-SP fora:
 * SVC-AN respondeu 107.
 */
class NFeStatusServico
{
    public const EM_OPERACAO = '107';

    public function __construct(
        private readonly NFeToolsFactory $toolsFactory,
        private readonly NFeCertificateService $certificateService,
    ) {
    }

    /** @return array{cStat: string, xMotivo: string} */
    public function sp(): array
    {
        $tools = $this->toolsFactory->make($this->certificateService->load());

        return $this->ler($tools->sefazStatus($this->uf(), null, true));
    }

    /** @return array{cStat: string, xMotivo: string} */
    public function svcAn(): array
    {
        $contingencia = new Contingency();
        $contingencia->activate($this->uf(), 'Consulta de status do servico SVC-AN', Contingency::SVCAN);
        $tools = $this->toolsFactory->make($this->certificateService->load(), $contingencia);

        return $this->ler($tools->sefazStatus($this->uf(), null, false));
    }

    private function uf(): string
    {
        return (string) Company::query()->firstOrFail()->state;
    }

    /** @return array{cStat: string, xMotivo: string} */
    private function ler(string $resposta): array
    {
        $xml = new SimpleXMLElement($resposta);
        $xml->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        return [
            'cStat' => (string) ($xml->xpath('//n:retConsStatServ/n:cStat')[0] ?? $xml->xpath('//cStat')[0] ?? ''),
            'xMotivo' => (string) ($xml->xpath('//n:retConsStatServ/n:xMotivo')[0] ?? $xml->xpath('//xMotivo')[0] ?? ''),
        ];
    }
}
