<?php

namespace App\Console\Commands;

use App\Services\NFe\NFeContingenciaService;
use App\Services\NFe\NFeStatusServico;
use Illuminate\Console\Command;
use Throwable;

/**
 * Liga, desliga e mostra a contingência SVC-AN da NF-e (11/12/2026: SEFAZ-SP
 * fora do ar desde 01:05). Ver NFeContingenciaService.
 *
 *   php artisan nfe:contingencia status
 *   php artisan nfe:contingencia ativar --motivo="SEFAZ-SP fora do ar desde 01:05 de 11/12/2026"
 *   php artisan nfe:contingencia desativar
 *   php artisan nfe:contingencia verificar   (agendado de 5 em 5 min)
 */
class NfeContingencia extends Command
{
    protected $signature = 'nfe:contingencia
        {acao=status : status | ativar | desativar | verificar}
        {--motivo= : Justificativa (xJust), 15 a 256 caracteres; obrigatória para ativar}
        {--sem-consultar : status sem consultar a SEFAZ-SP e a SVC-AN}';

    protected $description = 'Contingência SVC-AN da NF-e: status, ativar, desativar ou verificar (automático)';

    public function handle(NFeContingenciaService $contingencia, NFeStatusServico $status): int
    {
        return match ($this->argument('acao')) {
            'status' => $this->status($contingencia, $status),
            'ativar' => $this->ativar($contingencia),
            'desativar' => $this->desativar($contingencia),
            'verificar' => $this->verificar($contingencia),
            default => $this->invalida(),
        };
    }

    private function status(NFeContingenciaService $contingencia, NFeStatusServico $status): int
    {
        $atual = $contingencia->atual();

        if ($atual) {
            $this->warn("CONTINGÊNCIA ATIVA: {$atual->tipo} (tpEmis {$atual->tp_emis}) desde {$atual->desde->timezone('America/Sao_Paulo')->format('d/m/Y H:i:s')} ({$atual->ativada_por})");
            $this->line("Motivo (xJust): {$atual->motivo}");
        } else {
            $this->info('Contingência desligada: notas saem normais (tpEmis 1) pela SEFAZ-SP.');
        }

        $falhas = $contingencia->falhasSp();
        $this->line('Falhas seguidas com a SEFAZ-SP: '.($falhas['n'] ?? 0).($falhas ? " (desde {$falhas['primeira']}; última: ".($falhas['motivo'] ?? '').')' : ''));

        if ($this->option('sem-consultar')) {
            return self::SUCCESS;
        }

        foreach (['SEFAZ-SP' => fn () => $status->sp(), 'SVC-AN' => fn () => $status->svcAn()] as $nome => $consulta) {
            try {
                $r = $consulta();
                $this->line("{$nome}: {$r['cStat']} - {$r['xMotivo']}");
            } catch (Throwable $e) {
                $this->line("{$nome}: sem resposta (".mb_substr($e->getMessage(), 0, 150).')');
            }
        }

        return self::SUCCESS;
    }

    private function ativar(NFeContingenciaService $contingencia): int
    {
        $motivo = (string) $this->option('motivo');

        if (trim($motivo) === '') {
            $this->error('Informe --motivo="..." (15 a 256 caracteres): vai no xJust de cada nota.');

            return self::FAILURE;
        }

        if ($atual = $contingencia->atual()) {
            $this->warn("Já está ativa desde {$atual->desde} ({$atual->tipo}). Nada mudou.");

            return self::SUCCESS;
        }

        try {
            $nova = $contingencia->ativar($motivo, 'manual');
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->warn("Contingência {$nova->tipo} ATIVADA desde {$nova->desde->timezone('America/Sao_Paulo')->format('d/m/Y H:i:s')}.");
        $this->line('Notas novas saem com tpEmis 6. Para as presas: php artisan nfe:retry-stuck --simular, depois nfe:retry-stuck --forcar --sincrono.');

        return self::SUCCESS;
    }

    private function desativar(NFeContingenciaService $contingencia): int
    {
        $antiga = $contingencia->desativar('manual');
        $antiga
            ? $this->info("Contingência desativada (estava ativa desde {$antiga->desde}).")
            : $this->info('Não havia contingência ativa.');

        return self::SUCCESS;
    }

    private function verificar(NFeContingenciaService $contingencia): int
    {
        $this->line($contingencia->verificar());

        return self::SUCCESS;
    }

    private function invalida(): int
    {
        $this->error('Ação inválida. Use: status, ativar, desativar ou verificar.');

        return self::FAILURE;
    }
}
