<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Marketplace\Models\CorreiosPrePostagem;
use Com\Tecnick\Barcode\Barcode;
use FPDF;

/**
 * Etiqueta 10x15 da pré-postagem dos Correios em PDF, gerada no servidor
 * pra entrar na impressão automática (LabelFetchService). É o layout
 * definitivo (usuário, 2026-09-28): a tela do menu Correios mostra e
 * imprime este mesmo PDF (CorreiosController::etiqueta); o
 * ShippingFiscalLabel.vue ficou só como prévia do formulário, antes do QR.
 *
 * Mesmas três áreas da etiqueta da tela: QR + código de postagem + CEP;
 * remetente; declaração + DANFE (Code128 da chave). Acrescenta o
 * destinatário e o SKU | QTD de cada item, que é por onde o galpão confere
 * a caixa (mesma faixa das etiquetas da Shopee/ML).
 */
class CorreiosLabelPdf
{
    private const LARGURA = 100.0;

    private const ALTURA = 150.0;

    private const MARGEM = 4.0;

    /**
     * Logo do canal no canto do destinatário, versão só preto (a térmica
     * imprime limpo), largura em mm. Amazon 287x89 px → 18 x 5,6 mm.
     * KazaKora (pedido do Lira 2026-10-16: pedido do site sai com a MESMA
     * etiqueta da Amazon, só trocando o logo) 505x84 px → 28 x 4,7 mm:
     * o logo é mais comprido, então ganha largura pra ter altura parecida.
     * FerraKora (pedido do Lira 2026-10-28: pedido da FerraKora saía com o
     * nome KazaKora e sem o logo dela) 420x135 px → 28 x 9 mm: o logo
     * oficial é 3D, então vai em cinza sobre preto, como no topo do site.
     * 14/11/2026: trocado pelo logo da marca nova ("FerraKora" do site), em
     * preto sobre branco, no mesmo arquivo e tamanho.
     */
    private const LOGOS = [
        'amazon' => ['arquivo' => 'etiquetas/amazon.png', 'largura' => 18.0],
        'kazakora' => ['arquivo' => 'etiquetas/kazakora.png', 'largura' => 28.0],
        'ferrakora' => ['arquivo' => 'etiquetas/ferrakora.png', 'largura' => 28.0],
    ];

    public function render(CorreiosPrePostagem $pp): string
    {
        $pp->loadMissing('order.items.product', 'order.invoice');

        $pdf = new FPDF('P', 'mm', [self::LARGURA, self::ALTURA]);
        $pdf->SetMargins(self::MARGEM, self::MARGEM, self::MARGEM);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();
        $pdf->SetLineWidth(0.6);
        $util = self::LARGURA - 2 * self::MARGEM;
        $empresa = Company::query()->first();
        // Devolução (Lira 2026-10-29): a cliente remete e a KazaKora recebe;
        // sem DANFE da venda, só a declaração do que volta.
        $devolucao = (bool) $pp->devolucao;
        $cepDestino = $devolucao ? $empresa?->zip : $pp->zip;

        // 1. QR + código de postagem + CEP.
        $qrLado = 40.0;
        $this->qr($pdf, (string) $pp->qr_payload, self::MARGEM, self::MARGEM, $qrLado);

        $x = self::MARGEM + $qrLado + 3;
        $w = self::LARGURA - self::MARGEM - $x;
        $this->kicker($pdf, $x, 5, $w, 'Código de postagem');
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->SetXY($x, 9);
        $pdf->MultiCell($w, 4.6, $this->t($pp->codigo_objeto ?: $pp->correios_id), 0, 'C');
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetX($x);
        $pdf->Cell($w, 4, $this->t($pp->service_label.' · '.$pp->weight_grams.' g'), 0, 1, 'C');
        // CEP em código de barras (pedido dos Correios, 2026-10-05). O
        // número fica escrito no título, pra digitar se a leitura falhar.
        $pdf->Line($x, 21, self::LARGURA - self::MARGEM, 21);
        $this->kicker($pdf, $x, 22.5, $w, 'CEP destinatário '.$this->cep($cepDestino));
        $digitosCep = preg_replace('/\D/', '', (string) $cepDestino);

        if (strlen($digitosCep) === 8) {
            $this->cepEmBarras($pdf, $digitosCep, $x, 27, $w, 16);
        } else {
            $pdf->SetFont('Helvetica', 'B', 18);
            $pdf->SetXY($x, 30);
            $pdf->Cell($w, 8, $this->t($this->cep($cepDestino)), 0, 0, 'C');
        }

        $y = self::MARGEM + $qrLado + 2;
        $pdf->Line(self::MARGEM, $y, self::LARGURA - self::MARGEM, $y);

        if ($devolucao) {
            return $this->restoDaDevolucao($pdf, $pp, $empresa, $y);
        }

        // 2. Destinatário. Pedido da Amazon leva o logo da Amazon e pedido
        // do kazakora.com o da KazaKora, no mesmo canto; o nome encolhe pra
        // não passar por baixo dele.
        $larguraNome = $util;

        if ($logo = $this->logoDoCanal($pp)) {
            $pdf->Image(resource_path($logo['arquivo']), self::LARGURA - self::MARGEM - $logo['largura'], $y + 1.5, $logo['largura']);
            $larguraNome = $util - $logo['largura'] - 2;
        }

        $this->kicker($pdf, self::MARGEM, $y + 1, $larguraNome, 'Destinatário', 'L');
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->SetXY(self::MARGEM, $y + 5);
        $pdf->Cell($larguraNome, 4.5, $this->caber($pdf, (string) $pp->customer_name, $larguraNome), 0, 1);
        $pdf->SetFont('Helvetica', '', 8);
        foreach ($this->enderecoDestinatario($pp) as $linha) {
            $pdf->SetX(self::MARGEM);
            $pdf->Cell($util, 3.6, $this->t($linha), 0, 1);
        }

        $y = $pdf->GetY() + 1.5;
        $pdf->Line(self::MARGEM, $y, self::LARGURA - self::MARGEM, $y);

        // 3. Remetente.
        $this->kicker($pdf, self::MARGEM, $y + 1, $util, 'Remetente', 'L');
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->SetXY(self::MARGEM, $y + 5);
        $pdf->Cell($util, 4, $this->t($this->lojaRemetente($pp).($empresa?->cnpj ? ' · CNPJ '.$empresa->cnpj : '')), 0, 1);
        $pdf->SetFont('Helvetica', '', 7.5);
        foreach ($this->enderecoEmpresa($empresa) as $linha) {
            $pdf->SetX(self::MARGEM);
            $pdf->Cell($util, 3.4, $this->t($linha), 0, 1);
        }

        $y = $pdf->GetY() + 1.5;
        $pdf->Line(self::MARGEM, $y, self::LARGURA - self::MARGEM, $y);

        // 4. Declaração do produto + DANFE — tudo na MESMA etiqueta (pedido
        // do usuário 2026-09-25: a folha separada de declaração saía como
        // uma 2ª etiqueta, "o certo é gerar só 1").
        $yDanfe = self::ALTURA - self::MARGEM - 24;
        $this->kicker($pdf, self::MARGEM, $y + 1, $util, 'Declaração do produto', 'L');
        $this->declaracaoNaEtiqueta($pdf, $pp, $y + 5, $yDanfe - 2.5);

        $invoice = $pp->order?->invoice;
        $chave = preg_replace('/\D/', '', (string) $invoice?->chave_acesso);
        $pdf->Line(self::MARGEM, $yDanfe - 1.5, self::LARGURA - self::MARGEM, $yDanfe - 1.5);
        $this->kicker($pdf, self::MARGEM, $yDanfe, $util / 2, 'Código DANFE', 'L');
        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->SetXY(self::MARGEM + $util / 2, $yDanfe);
        $pdf->Cell($util / 2, 3, $this->t('DANFE / NF '.($invoice?->numero ?? '—').($invoice?->serie ? ' série '.$invoice->serie : '')), 0, 0, 'R');

        if (strlen($chave) === 44) {
            $this->code128($pdf, $chave, self::MARGEM, $yDanfe + 4, $util, 12);
            $pdf->SetFont('Courier', 'B', 7.5);
            $pdf->SetXY(self::MARGEM, $yDanfe + 17);
            $pdf->Cell($util, 3.5, trim(chunk_split($chave, 4, ' ')), 0, 0, 'C');
        }

        $pdf->SetFont('Helvetica', '', 6.5);
        $pdf->SetXY(self::MARGEM, self::ALTURA - self::MARGEM - 2.5);
        $pdf->Cell($util, 3, $this->t(trim(trim($this->nomeDoCanal($pp).' '.($pp->external_order_id ?? '')).' · Pedido #'.$pp->order_id)), 0, 0, 'C');

        return $pdf->Output('S');
    }

    /**
     * Destinatário (KazaKora), remetente (cliente), declaração do que volta
     * e rodapé "Devolução". Sem logo do canal e sem DANFE: a nota da venda
     * não acompanha o objeto que volta.
     */
    private function restoDaDevolucao(FPDF $pdf, CorreiosPrePostagem $pp, ?Company $empresa, float $y): string
    {
        $util = self::LARGURA - 2 * self::MARGEM;

        $this->kicker($pdf, self::MARGEM, $y + 1, $util, 'Destinatário', 'L');
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->SetXY(self::MARGEM, $y + 5);
        $pdf->Cell($util, 4.5, $this->t($this->lojaRemetente($pp).($empresa?->cnpj ? ' · CNPJ '.$empresa->cnpj : '')), 0, 1);
        $pdf->SetFont('Helvetica', '', 8);
        foreach ($this->enderecoEmpresa($empresa) as $linha) {
            $pdf->SetX(self::MARGEM);
            $pdf->Cell($util, 3.6, $this->t($linha), 0, 1);
        }

        $y = $pdf->GetY() + 1.5;
        $pdf->Line(self::MARGEM, $y, self::LARGURA - self::MARGEM, $y);

        $this->kicker($pdf, self::MARGEM, $y + 1, $util, 'Remetente', 'L');
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->SetXY(self::MARGEM, $y + 5);
        $pdf->Cell($util, 4, $this->caber($pdf, (string) $pp->customer_name, $util), 0, 1);
        $pdf->SetFont('Helvetica', '', 7.5);
        foreach ([...$this->enderecoDestinatario($pp), 'CEP '.$this->cep($pp->zip)] as $linha) {
            $pdf->SetX(self::MARGEM);
            $pdf->Cell($util, 3.4, $this->t($linha), 0, 1);
        }

        $y = $pdf->GetY() + 1.5;
        $pdf->Line(self::MARGEM, $y, self::LARGURA - self::MARGEM, $y);

        // O que a cliente declarou no formulário (pode ser só parte do pedido).
        $declarado = $pp->replicate()->setRelation('order', null);
        $this->kicker($pdf, self::MARGEM, $y + 1, $util, 'Declaração do produto', 'L');
        $this->declaracaoNaEtiqueta($pdf, $declarado, $y + 5, self::ALTURA - self::MARGEM - 5);

        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->SetXY(self::MARGEM, self::ALTURA - self::MARGEM - 2.5);
        $pdf->Cell($util, 3, $this->t(trim('DEVOLUÇÃO · '.trim($this->nomeDoCanal($pp).' '.($pp->external_order_id ?? '')).' · Pedido #'.$pp->order_id)), 0, 0, 'C');

        return $pdf->Output('S');
    }

    /**
     * Nome + COR e quantidade de cada produto, SKU embaixo em fonte menor,
     * no espaço entre o remetente e a DANFE. Até ~3 produtos cabem no
     * tamanho cheio; com mais, a linha encolhe; se nem assim couber, cai
     * pra lista corrida "SKU | QTD" — nunca vira uma 2ª etiqueta.
     */
    private function declaracaoNaEtiqueta(FPDF $pdf, CorreiosPrePostagem $pp, float $topo, float $base): void
    {
        $linhas = $this->linhasDaDeclaracao($pp);
        $util = self::LARGURA - 2 * self::MARGEM;
        $disponivel = $base - $topo;

        $tamanhos = [
            ['altura' => 9.0, 'nome' => 8.5, 'sku' => 6.5, 'qtd' => 14],
            ['altura' => 6.5, 'nome' => 7.0, 'sku' => 5.5, 'qtd' => 10],
        ];
        $tamanho = collect($tamanhos)->first(fn ($t) => count($linhas) * $t['altura'] <= $disponivel);

        if (! $tamanho || $linhas === []) {
            $pdf->SetFont('Helvetica', 'B', 7);
            $pdf->SetXY(self::MARGEM, $topo);
            $pdf->MultiCell($util, 3.2, $this->t($this->declaracao($pp)), 0, 'L');

            return;
        }

        $larguraQtd = 14.0;
        $larguraNome = $util - $larguraQtd - 1.5;
        $y = $topo;

        foreach ($linhas as $i => $linha) {
            // A cor nunca é cortada (é ela que separa as variações de mesmo
            // nome); quem encolhe é o nome.
            $cor = $linha['cor'] ? $this->t(' — '.mb_strtoupper($linha['cor'])) : '';

            $pdf->SetFont('Helvetica', 'B', $tamanho['nome']);
            $pdf->SetXY(self::MARGEM, $y);
            $pdf->Cell($larguraNome, $tamanho['altura'] * 0.5, $this->caber($pdf, $linha['nome'], $larguraNome - $pdf->GetStringWidth($cor)).$cor, 0, 0, 'L');

            $pdf->SetFont('Helvetica', '', $tamanho['sku']);
            $pdf->SetXY(self::MARGEM, $y + $tamanho['altura'] * 0.5);
            $pdf->Cell($larguraNome, $tamanho['altura'] * 0.4, $this->t('SKU '.($linha['sku'] ?: '—')), 0, 0, 'L');

            // Quantidade em destaque à direita — é o número que confere a caixa.
            $pdf->SetFont('Helvetica', 'B', $tamanho['qtd']);
            $pdf->SetXY(self::LARGURA - self::MARGEM - $larguraQtd, $y);
            $pdf->Cell($larguraQtd, $tamanho['altura'] - 1, $this->t($linha['quantidade'].'x'), 0, 0, 'R');

            if ($i < count($linhas) - 1) {
                $pdf->SetLineWidth(0.15);
                $pdf->Line(self::MARGEM, $y + $tamanho['altura'] - 0.6, self::LARGURA - self::MARGEM, $y + $tamanho['altura'] - 0.6);
                $pdf->SetLineWidth(0.6);
            }

            $y += $tamanho['altura'];
        }
    }

    /** Rodapé: "Amazon 701-..." / "KazaKora" ou "FerraKora" (site) / "Mercado livre ...". */
    private function nomeDoCanal(CorreiosPrePostagem $pp): string
    {
        if ($this->ehFerraKora($pp)) {
            return 'FerraKora';
        }

        if ($this->logoDoCanal($pp) === self::LOGOS['kazakora']) {
            return 'KazaKora';
        }

        return $pp->origin ? ucfirst(str_replace('_', ' ', $pp->origin)) : '';
    }

    /** Nome da loja no remetente: pedido da FerraKora sai como FerraKora (mesmo CNPJ). */
    private function lojaRemetente(CorreiosPrePostagem $pp): string
    {
        return $this->ehFerraKora($pp) ? 'FerraKora' : 'KazaKora';
    }

    private function ehFerraKora(CorreiosPrePostagem $pp): bool
    {
        return ($pp->origin ?: $pp->order?->origin) === Order::ORIGIN_STORE
            && $pp->order?->site_origem === Order::SITE_FERRAKORA;
    }

    /**
     * Amazon → logo da Amazon. Site kazakora.com (origin "loja" SEM
     * site_origem) → logo da KazaKora; FerraKora (site_origem "ferrakora")
     * → logo da FerraKora. Beauty Kora e demais canais: sem logo, como antes.
     *
     * @return array{arquivo: string, largura: float}|null
     */
    private function logoDoCanal(CorreiosPrePostagem $pp): ?array
    {
        $chave = match ($pp->origin ?: $pp->order?->origin) {
            Order::ORIGIN_AMAZON => 'amazon',
            Order::ORIGIN_STORE => match (true) {
                blank($pp->order?->site_origem) => 'kazakora',
                $this->ehFerraKora($pp) => 'ferrakora',
                default => null,
            },
            default => null,
        };

        $logo = $chave ? self::LOGOS[$chave] : null;

        return $logo && is_file(resource_path($logo['arquivo'])) ? $logo : null;
    }

    /** Corta com reticências o que não cabe numa linha da largura dada. */
    private function caber(FPDF $pdf, string $texto, float $largura): string
    {
        $convertido = $this->t($texto);

        if ($pdf->GetStringWidth($convertido) <= $largura) {
            return $convertido;
        }

        while ($convertido !== '' && $pdf->GetStringWidth($convertido.'...') > $largura) {
            $convertido = substr($convertido, 0, -1);
        }

        return rtrim($convertido).'...';
    }

    /**
     * Um produto por linha (itens repetidos do mesmo produto somam), na
     * ordem do pedido. Cor do cadastro do produto; nome sem a cor no fim,
     * pra ela não aparecer duas vezes.
     *
     * @return list<array{nome: string, cor: ?string, sku: ?string, quantidade: int}>
     */
    private function linhasDaDeclaracao(CorreiosPrePostagem $pp): array
    {
        $itens = $pp->order?->items ?? collect();

        if ($itens->isEmpty()) {
            return collect($pp->content_items ?? [])->map(fn ($i) => [
                'nome' => (string) ($i['conteudo'] ?? 'Produto'),
                'cor' => null,
                'sku' => $i['sku'] ?? null,
                'quantidade' => (int) ($i['quantidade'] ?? 1),
            ])->values()->all();
        }

        return $itens
            // SKU de expedição (21/12/2026): agrupa e nomeia pelo cadastro
            // canônico; a cor continua a do cadastro do anúncio.
            ->groupBy(fn ($item) => ItemDeExpedicao::produtoId($item) ?? 'n:'.$item->product_name)
            ->map(function ($grupo) {
                $produto = $grupo->first()->product;
                $nome = $produto ? $produto->paraExpedicao()->name : (string) $grupo->first()->product_name;
                $cor = $produto?->color ? trim($produto->color) : null;

                if ($cor && str_ends_with(mb_strtolower($nome), ' '.mb_strtolower($cor))) {
                    $nome = trim(mb_substr($nome, 0, mb_strlen($nome) - mb_strlen($cor)));
                }

                return ['nome' => $nome, 'cor' => $cor, 'sku' => $produto?->skuProvisorio() ? 'PROVISÓRIO' : $produto?->skuDeExpedicao(), 'quantidade' => (int) $grupo->sum('quantity')];
            })
            ->values()
            ->all();
    }

    private function qr(FPDF $pdf, string $conteudo, float $x, float $y, float $lado): void
    {
        $pdf->Rect($x, $y, $lado, $lado);

        if ($conteudo === '') {
            return;
        }

        $codigo = (new Barcode)->getBarcodeObj('QRCODE,M', $conteudo, -1, -1);
        $modulos = $codigo->getArray()['ncols'];
        // 2mm de respiro dentro da moldura (zona quieta do QR).
        $modulo = ($lado - 4) / $modulos;

        foreach ($codigo->getBarsArray('XYWH') as [$bx, $by, $bw, $bh]) {
            $pdf->Rect($x + 2 + $bx * $modulo, $y + 2 + $by * $modulo, $bw * $modulo, $bh * $modulo, 'F');
        }
    }

    private function code128(FPDF $pdf, string $conteudo, float $x, float $y, float $largura, float $altura): void
    {
        $codigo = (new Barcode)->getBarcodeObj('C128C', $conteudo, -1, -1);
        $modulo = $largura / $codigo->getArray()['ncols'];

        foreach ($codigo->getBarsArray('XYWH') as [$bx, , $bw]) {
            $pdf->Rect($x + $bx * $modulo, $y, $bw * $modulo, $altura, 'F');
        }
    }

    /**
     * Code128 do CEP centralizado na faixa. Barra de 0,5 mm = 4 pontos
     * exatos na térmica de 203 dpi, pra o leitor dos Correios pegar sem
     * borrão; o que sobra dos lados é a zona quieta.
     */
    private function cepEmBarras(FPDF $pdf, string $digitos, float $x, float $y, float $largura, float $altura): void
    {
        $colunas = (new Barcode)->getBarcodeObj('C128C', $digitos, -1, -1)->getArray()['ncols'];
        $larguraBarras = min($largura, $colunas * 0.5);

        $this->code128($pdf, $digitos, $x + ($largura - $larguraBarras) / 2, $y, $larguraBarras, $altura);
    }

    private function kicker(FPDF $pdf, float $x, float $y, float $w, string $texto, string $alinhamento = 'C'): void
    {
        $pdf->SetFont('Helvetica', 'B', 6.5);
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, 3.5, $this->t(mb_strtoupper($texto)), 0, 0, $alinhamento);
    }

    private function declaracao(CorreiosPrePostagem $pp): string
    {
        $itens = $pp->order?->items ?? collect();

        if ($itens->isEmpty()) {
            return collect($pp->content_items ?? [])->map(fn ($i) => ($i['conteudo'] ?? '').' | QTD: '.($i['quantidade'] ?? 1))->implode(', ');
        }

        return $itens
            ->groupBy(fn ($item) => ItemDeExpedicao::rotuloEtiqueta($item))
            ->map(fn ($grupo, $sku) => $sku.' | QTD: '.str_pad((string) $grupo->sum('quantity'), 2, '0', STR_PAD_LEFT))
            ->implode(', ');
    }

    /**
     * @return array<int, string>
     */
    private function enderecoDestinatario(CorreiosPrePostagem $pp): array
    {
        return array_values(array_filter([
            trim($pp->street.', '.$pp->number.($pp->complement ? ' - '.$pp->complement : '')),
            trim(($pp->neighborhood ? $pp->neighborhood.' — ' : '').$pp->city.'/'.$pp->state),
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function enderecoEmpresa(?Company $empresa): array
    {
        if (! $empresa) {
            return [];
        }

        return array_values(array_filter([
            trim($empresa->street.', '.$empresa->number.($empresa->complement ? ' - '.$empresa->complement : '')),
            trim(($empresa->neighborhood ? $empresa->neighborhood.' — ' : '').$empresa->city.'/'.$empresa->state.' · CEP '.$this->cep($empresa->zip)),
        ]));
    }

    private function cep(?string $cep): string
    {
        $digitos = preg_replace('/\D/', '', (string) $cep);

        return strlen($digitos) === 8 ? substr($digitos, 0, 5).'-'.substr($digitos, 5) : (string) $cep;
    }

    /** FPDF só fala latin1 nas fontes padrão. */
    private function t(?string $texto): string
    {
        return (string) iconv('UTF-8', 'windows-1252//TRANSLIT', (string) $texto);
    }
}
