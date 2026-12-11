<?php

namespace App\Console\Commands;

use App\Services\J3\J3Client;
use Illuminate\Console\Command;

/**
 * Cadastra na loja da J3 a URL do webhook de status (orderStatusWebhookUrl,
 * PATCH /api/store/update). Rodar uma vez depois do deploy, com
 * J3_WEBHOOK_SECRET no .env. A loja é a do CNPJ do J3_SELLER_CNPJ ou, sem
 * ele, o CNPJ da empresa (config loja.empresa.cnpj).
 */
class CadastrarWebhookJ3 extends Command
{
    protected $signature = 'j3:cadastrar-webhook {--cnpj= : CNPJ da loja na J3} {--simular : só mostra a URL}';

    protected $description = 'Cadastra na J3 a URL que avisa a mudança de status dos pedidos';

    public function handle(J3Client $j3): int
    {
        $segredo = (string) config('services.j3.webhook_secret');
        if ($segredo === '') {
            $this->error('Falta J3_WEBHOOK_SECRET no .env.');

            return self::FAILURE;
        }

        $cnpj = preg_replace('/\D/', '', (string) ($this->option('cnpj') ?: config('services.j3.seller_cnpj') ?: config('loja.empresa.cnpj')));
        $url = route('api.j3.webhook', ['segredo' => $segredo]);
        $this->line("Loja {$cnpj} → ".str_replace($segredo, '***', $url));

        if ($this->option('simular')) {
            return self::SUCCESS;
        }

        $resposta = $j3->cadastrarWebhookDaLoja($cnpj, $url);
        $this->line(json_encode($resposta, JSON_UNESCAPED_UNICODE));

        if (($resposta['success'] ?? null) === false) {
            $this->error('A J3 não aceitou o cadastro.');

            return self::FAILURE;
        }

        $this->info('Webhook cadastrado na J3.');

        return self::SUCCESS;
    }
}
