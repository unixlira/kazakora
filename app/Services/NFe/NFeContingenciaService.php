<?php

namespace App\Services\NFe;

use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Fiscal\Models\NfeContingencia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use NFePHP\NFe\Factories\Contingency;
use RuntimeException;
use Throwable;

/**
 * Contingência SVC-AN da NF-e.
 *
 * Incidente 11/12/2026: a SEFAZ-SP saiu do ar à 01:05 ("Connection reset"
 * no TLS, depois "Serviço indisponível") e cerca de 10 notas ficaram
 * presas em `signed`, sem etiqueta. A SVC-AN (Sefaz Virtual de
 * Contingência do Ambiente Nacional) atende SP nesses casos: a nota sai com
 * tpEmis=6, dhCont (hora em que entramos em contingência) e xJust (motivo),
 * e é autorizada pela SVC-AN, que repassa para a SEFAZ-SP quando ela volta.
 *
 * - Estado: tabela nfe_contingencias (sobrevive a deploy).
 * - Ativação automática (verificar(), agendado de 5 em 5 min): N falhas
 *   seguidas de comunicação com a SEFAZ-SP ao longo de pelo menos
 *   `janela_minutos`, E a SVC-AN respondendo 107. Só no servidor de
 *   produção (nfe.automatico_host): o homolog tem o mesmo certificado.
 * - Desativação automática: a SEFAZ-SP voltou a responder 107.
 * - Manual: php artisan nfe:contingencia {status|ativar|desativar}.
 */
class NFeContingenciaService
{
    public const TIPO_SVCAN = 'SVCAN';

    public const TP_EMIS_SVCAN = 6;

    public const TP_EMIS_SVCRS = 7;

    private const CACHE_FALHAS = 'nfe.contingencia.falhas_sp';

    public function __construct(
        private readonly NFeStatusServico $status,
        private readonly AlertasAdmin $alertas,
    ) {
    }

    public function atual(): ?NfeContingencia
    {
        return NfeContingencia::query()->whereNull('desativada_em')->latest('id')->first();
    }

    public function ativa(): bool
    {
        return $this->atual() !== null;
    }

    /**
     * @param  bool  $conferirSvc  pergunta à SVC-AN antes (cStat 107) — só
     *                             não pergunta quem acabou de perguntar.
     */
    public function ativar(string $motivo, string $origem = 'manual', bool $conferirSvc = true): NfeContingencia
    {
        $motivo = trim(preg_replace('/\s+/', ' ', $motivo));
        $tamanho = mb_strlen($motivo);

        if ($tamanho < 15 || $tamanho > 256) {
            throw new InvalidArgumentException("O motivo (xJust) precisa ter entre 15 e 256 caracteres; tem {$tamanho}.");
        }

        if ($atual = $this->atual()) {
            return $atual;
        }

        if ($conferirSvc) {
            $svc = $this->status->svcAn();

            if ($svc['cStat'] !== NFeStatusServico::EM_OPERACAO) {
                throw new RuntimeException("A SVC-AN não está em operação ({$svc['cStat']} - {$svc['xMotivo']}). Contingência não ativada.");
            }
        }

        $contingencia = NfeContingencia::query()->create([
            'tipo' => self::TIPO_SVCAN,
            'tp_emis' => self::TP_EMIS_SVCAN,
            // dhCont não pode ser posterior à emissão: grava sem fração e
            // um pouco antes de agora, para nenhuma nota montada no mesmo
            // segundo ficar com dhEmi < dhCont.
            'desde' => now()->startOfSecond()->subSeconds(5),
            'motivo' => $motivo,
            'ativada_por' => $origem,
        ]);

        Cache::forget(self::CACHE_FALHAS);
        Log::warning('nfe.contingencia.ativada', ['id' => $contingencia->id, 'origem' => $origem, 'motivo' => $motivo]);

        rescue(fn () => $this->alertas->resolver(AlertasAdmin::NFE_CONTINGENCIA, 'desativada'), report: false);
        rescue(fn () => $this->alertas->disparar(
            AlertasAdmin::NFE_CONTINGENCIA,
            'ativa',
            'NF-e em CONTINGÊNCIA SVC-AN (SEFAZ-SP fora do ar)',
            "Contingência SVC-AN ativada ({$origem}) às ".$contingencia->desde->timezone('America/Sao_Paulo')->format('d/m H:i').". Motivo: {$motivo}. As notas novas saem com tpEmis 6 e são autorizadas pela SVC-AN; as presas sem resposta da SEFAZ-SP são remontadas com o mesmo número. A contingência desliga sozinha quando a SEFAZ-SP voltar (nfe:contingencia verificar, de 5 em 5 min).",
            '/admin/notas-fiscais',
        ), report: false);

        return $contingencia;
    }

    public function desativar(string $origem = 'manual'): ?NfeContingencia
    {
        $atual = $this->atual();

        if ($atual === null) {
            return null;
        }

        $atual->update(['desativada_em' => now(), 'desativada_por' => $origem]);
        Cache::forget(self::CACHE_FALHAS);
        Log::warning('nfe.contingencia.desativada', ['id' => $atual->id, 'origem' => $origem]);

        rescue(fn () => $this->alertas->resolver(AlertasAdmin::NFE_CONTINGENCIA, 'ativa'), report: false);
        rescue(fn () => $this->alertas->disparar(
            AlertasAdmin::NFE_CONTINGENCIA,
            'desativada',
            'NF-e: contingência SVC-AN desligada, SEFAZ-SP de volta',
            "Contingência SVC-AN desativada ({$origem}) às ".now()->timezone('America/Sao_Paulo')->format('d/m H:i').'. As notas novas voltam a sair normais pela SEFAZ-SP. Notas autorizadas na SVC-AN continuam válidas (a SVC-AN repassa para a SP). Confira com nfe:retry-stuck --so-conferir as que ficaram sem resposta.',
            '/admin/notas-fiscais',
        ), report: false);

        return $atual->fresh();
    }

    /** A contingência ativa no formato da sped-nfe, ou null. */
    public function contingenciaSped(): ?Contingency
    {
        $atual = $this->atual();

        return $atual ? self::sped($atual->tipo, $atual->desde->getTimestamp(), $atual->motivo) : null;
    }

    /** Campos do ide para a nota montada agora, ou null se não há contingência. */
    public function camposIde(): ?array
    {
        $atual = $this->atual();

        if ($atual === null) {
            return null;
        }

        return [
            'tpEmis' => (int) $atual->tp_emis,
            'dhCont' => $atual->desde->copy()->timezone('America/Sao_Paulo')->format('Y-m-d\TH:i:sP'),
            'xJust' => $atual->motivo,
        ];
    }

    /**
     * Para onde mandar um XML já montado: tpEmis 6 vai para a SVC-AN com o
     * dhCont/xJust que estão no próprio XML (mesmo que a contingência já
     * tenha sido desligada, quem responde por essa chave é a SVC).
     */
    public static function contingenciaDoXml(string $xml): ?Contingency
    {
        $tpEmis = self::tag($xml, 'tpEmis');

        if (! in_array($tpEmis, ['6', '7'], true)) {
            return null;
        }

        $dhCont = self::tag($xml, 'dhCont');
        $xJust = self::tag($xml, 'xJust');

        return self::sped(
            $tpEmis === '6' ? self::TIPO_SVCAN : 'SVCRS',
            $dhCont ? Carbon::parse($dhCont)->getTimestamp() : now()->getTimestamp(),
            $xJust ?: 'NF-e emitida em contingencia SVC',
        );
    }

    /** Para consultar uma chave: a de tpEmis 6 é consultada na SVC-AN. */
    public static function contingenciaDaChave(?string $chave): ?Contingency
    {
        $tpEmis = self::tpEmisDaChave($chave);

        if (! in_array($tpEmis, [self::TP_EMIS_SVCAN, self::TP_EMIS_SVCRS], true)) {
            return null;
        }

        return self::sped($tpEmis === self::TP_EMIS_SVCAN ? self::TIPO_SVCAN : 'SVCRS', now()->getTimestamp(), 'Consulta de NF-e emitida em contingencia SVC');
    }

    /** tpEmis fica na posição 35 da chave de acesso (índice 34). */
    public static function tpEmisDaChave(?string $chave): ?int
    {
        return ($chave !== null && strlen($chave) === 44) ? (int) $chave[34] : null;
    }

    private static function sped(string $tipo, int $timestamp, string $motivo): Contingency
    {
        return new Contingency((string) json_encode([
            'type' => $tipo,
            'timestamp' => $timestamp,
            'motive' => $motivo,
            'tpEmis' => $tipo === self::TIPO_SVCAN ? self::TP_EMIS_SVCAN : self::TP_EMIS_SVCRS,
        ]));
    }

    private static function tag(string $xml, string $tag): ?string
    {
        return preg_match('/<'.$tag.'>([^<]*)<\/'.$tag.'>/', $xml, $m) ? $m[1] : null;
    }

    /**
     * Falha de comunicação ou "serviço indisponível" — não rejeição de dado.
     * Só estas contam para entrar em contingência.
     */
    public static function eIndisponibilidade(Throwable $e): bool
    {
        if ($e instanceof \NFePHP\Common\Exception\SoapException) {
            return true;
        }

        return (bool) preg_match('/soap|curl|connection|conex|reset|timed? ?out|timeout|indispon|unavailable|empty reply|ssl|tls|could not resolve|handshake|\b50[234]\b/i', $e->getMessage());
    }

    /** cStat 108 = serviço paralisado momentaneamente; 109 = sem previsão. */
    public static function cStatDeIndisponibilidade(string $cStat): bool
    {
        return in_array($cStat, ['108', '109'], true);
    }

    public function registrarFalhaSp(string $motivo): void
    {
        $falhas = Cache::get(self::CACHE_FALHAS);
        $falhas = is_array($falhas) ? $falhas : ['n' => 0, 'primeira' => now()->toIso8601String()];
        $falhas['n']++;
        $falhas['ultima'] = now()->toIso8601String();
        $falhas['motivo'] = mb_substr($motivo, 0, 200);

        Cache::put(self::CACHE_FALHAS, $falhas, now()->addDay());
    }

    public function registrarSucessoSp(): void
    {
        Cache::forget(self::CACHE_FALHAS);
    }

    /** @return array{n: int, primeira: string, ultima?: string, motivo?: string}|null */
    public function falhasSp(): ?array
    {
        $falhas = Cache::get(self::CACHE_FALHAS);

        return is_array($falhas) ? $falhas : null;
    }

    public function noServidorDeProducao(): bool
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)) === strtolower((string) config('nfe.automatico_host'));
    }

    /**
     * Rodada agendada (5 em 5 min). Devolve o que fez, para o log do comando.
     */
    public function verificar(): string
    {
        if ($atual = $this->atual()) {
            try {
                $sp = $this->status->sp();
            } catch (Throwable $e) {
                return 'Contingência ativa; SEFAZ-SP ainda sem resposta ('.mb_substr($e->getMessage(), 0, 120).').';
            }

            if ($sp['cStat'] === NFeStatusServico::EM_OPERACAO) {
                $this->desativar('automatico');

                return "SEFAZ-SP voltou ({$sp['cStat']} - {$sp['xMotivo']}): contingência desativada.";
            }

            return "Contingência ativa desde {$atual->desde}; SEFAZ-SP respondeu {$sp['cStat']} - {$sp['xMotivo']}.";
        }

        $falhas = $this->falhasSp();
        $minimo = max(1, (int) config('nfe.contingencia.falhas_para_ativar', 3));
        $janela = max(0, (int) config('nfe.contingencia.janela_minutos', 10));

        if ($falhas === null || $falhas['n'] < $minimo) {
            return 'Sem contingência; falhas seguidas com a SEFAZ-SP: '.($falhas['n'] ?? 0)."/{$minimo}.";
        }

        if (Carbon::parse($falhas['primeira'])->gt(now()->subMinutes($janela))) {
            return "Sem contingência; {$falhas['n']} falhas, mas há menos de {$janela} min.";
        }

        if (! config('nfe.contingencia.automatica', true) || ! $this->noServidorDeProducao()) {
            return "SEFAZ-SP com {$falhas['n']} falhas seguidas; ativação automática desligada aqui. Use nfe:contingencia ativar.";
        }

        try {
            $svc = $this->status->svcAn();
        } catch (Throwable $e) {
            return 'SEFAZ-SP fora, e a SVC-AN também não respondeu ('.mb_substr($e->getMessage(), 0, 120).').';
        }

        if ($svc['cStat'] !== NFeStatusServico::EM_OPERACAO) {
            return "SEFAZ-SP fora, mas a SVC-AN respondeu {$svc['cStat']} - {$svc['xMotivo']}: contingência não ativada.";
        }

        $desde = Carbon::parse($falhas['primeira'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i');
        $this->ativar("SEFAZ-SP indisponivel desde {$desde}: {$falhas['n']} falhas seguidas de comunicacao no envio da NF-e", 'automatico', false);

        return 'Contingência SVC-AN ativada automaticamente.';
    }
}
