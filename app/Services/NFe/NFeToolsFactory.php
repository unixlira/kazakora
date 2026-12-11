<?php

namespace App\Services\NFe;

use App\Modules\Fiscal\Models\Company;
use NFePHP\Common\Certificate;
use NFePHP\NFe\Factories\Contingency;
use NFePHP\NFe\Tools;

class NFeToolsFactory
{
    /**
     * Com $contingencia (SVC-AN), a sped-nfe manda o envio e as consultas
     * para o webservice da SVC em vez do da SEFAZ do emitente.
     */
    public function make(Certificate $certificate, ?Contingency $contingencia = null): Tools
    {
        $company = Company::query()->firstOrFail();

        $config = json_encode([
            'atualizacao' => now()->toDateTimeString(),
            'tpAmb' => config('nfe.ambiente') === 'producao' ? 1 : 2,
            'razaosocial' => $company->razao_social,
            'cnpj' => preg_replace('/\D/', '', $company->cnpj),
            'siglaUF' => $company->state,
            'schemes' => 'PL_009_V4',
            'versao' => '4.00',
        ]);

        $tools = new Tools($config, $certificate);
        $tools->model(55);

        if ($contingencia !== null) {
            $tools->contingency = $contingencia;
        }

        return $tools;
    }
}
