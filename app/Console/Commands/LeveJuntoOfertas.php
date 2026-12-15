<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\OrderBump;
use Illuminate\Console\Command;

/**
 * Ofertas "Leve junto" (order bump) do pagamento do checkout, sem mexer em
 * código (pedido do Lira 15/12/2026). Exemplos:
 *
 *   php artisan loja:leve-junto                                  (lista)
 *   php artisan loja:leve-junto --produto=220 --preco1=49.90 --preco2=79.90
 *   php artisan loja:leve-junto --produto=220 --preco2=           (tira a opção de 2)
 *   php artisan loja:leve-junto --desligar=1
 *   php artisan loja:leve-junto --ligar=1
 *
 * O checkout mostra a primeira oferta ativa (menor ordem) que serve para o
 * carrinho. Preços são o TOTAL de 1 e de 2 unidades.
 */
class LeveJuntoOfertas extends Command
{
    protected $signature = 'loja:leve-junto
        {--produto= : id do produto da oferta (cria ou atualiza a oferta dele)}
        {--preco1= : preço total de 1 unidade}
        {--preco2= : preço total de 2 unidades (vazio = sem a opção de 2)}
        {--titulo= : nome curto no cartão do checkout}
        {--descricao= : linha de apoio no cartão}
        {--ordem= : ordem entre as ofertas ativas (menor aparece primeiro)}
        {--ligar= : id da oferta para ligar}
        {--desligar= : id da oferta para desligar}';

    protected $description = 'Lista, cria e liga/desliga as ofertas "Leve junto" do checkout';

    public function handle(): int
    {
        foreach (['ligar' => true, 'desligar' => false] as $opcao => $ativo) {
            if ($id = $this->option($opcao)) {
                $bump = OrderBump::query()->find($id);
                if (! $bump) {
                    $this->error("Oferta {$id} não existe.");

                    return self::FAILURE;
                }
                $bump->update(['ativo' => $ativo]);
                $this->info("Oferta {$id} ".($ativo ? 'ligada' : 'desligada').'.');
            }
        }

        if ($produtoId = $this->option('produto')) {
            $produto = Product::query()->find($produtoId);
            if (! $produto) {
                $this->error("Produto {$produtoId} não existe.");

                return self::FAILURE;
            }

            $bump = OrderBump::query()->firstOrNew(['product_id' => $produto->id]);
            $preco1 = $this->option('preco1');
            if ($preco1 !== null) {
                if (! is_numeric($preco1) || (float) $preco1 <= 0) {
                    $this->error('Preço de 1 unidade inválido.');

                    return self::FAILURE;
                }
                $bump->preco_1 = round((float) $preco1, 2);
            }
            if (! $bump->exists && $preco1 === null) {
                $this->error('Informe --preco1 para criar a oferta.');

                return self::FAILURE;
            }
            if ($this->input->hasParameterOption('--preco2')) {
                $preco2 = $this->option('preco2');
                if ($preco2 !== null && $preco2 !== '' && (! is_numeric($preco2) || (float) $preco2 <= 0)) {
                    $this->error('Preço de 2 unidades inválido.');

                    return self::FAILURE;
                }
                $bump->preco_2 = $preco2 === null || $preco2 === '' ? null : round((float) $preco2, 2);
            }
            foreach (['titulo', 'descricao', 'ordem'] as $campo) {
                if ($this->option($campo) !== null) {
                    $bump->{$campo} = $this->option($campo);
                }
            }
            $bump->ativo ??= true;
            $bump->save();
            $this->info("Oferta {$bump->id} gravada para o produto {$produto->id}.");
        }

        $this->table(
            ['id', 'produto', 'título', '1 un', '2 un', 'ativo', 'ordem'],
            OrderBump::query()->orderBy('ordem')->orderBy('id')->get()->map(fn (OrderBump $b) => [
                $b->id,
                $b->product_id,
                $b->titulo,
                number_format((float) $b->preco_1, 2, ',', '.'),
                $b->preco_2 !== null ? number_format((float) $b->preco_2, 2, ',', '.') : '-',
                $b->ativo ? 'sim' : 'não',
                $b->ordem,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
