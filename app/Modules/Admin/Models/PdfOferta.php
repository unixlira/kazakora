<?php

namespace App\Modules\Admin\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Oferta de infoproduto vista na Biblioteca de Anúncios da Meta
 * (Marketing > Oportunidades). Vem do importador
 * `pdf-oportunidades:importar`; não é editada pela tela.
 *
 * Duas listas (coluna radar): "pdf-mundo" (ebook/guia no mundo, 17/11) e
 * "low-ticket-latam" (infoproduto de US$ 1–30 em espanhol na América
 * Latina, 21/12).
 */
class PdfOferta extends Model
{
    public const RADAR_PDF_MUNDO = 'pdf-mundo';

    public const RADAR_LOW_TICKET = 'low-ticket-latam';

    public const RADARES = [
        self::RADAR_LOW_TICKET => 'Low ticket Latam',
        self::RADAR_PDF_MUNDO => 'PDF no mundo',
    ];

    public const FORMATOS = [
        'minidrama_ia' => 'Minidrama de IA',
        'video_longo' => 'Vídeo longo (história)',
        'pessoa_falando' => 'Pessoa falando',
        'texto_rolando' => 'Texto rolando',
        'animacao' => 'Animação',
        'video' => 'Vídeo curto',
        'imagem_capa_preco' => 'Imagem com capa e preço',
        'imagem' => 'Imagem',
        'carrossel' => 'Carrossel',
    ];

    public const DESTINOS = [
        'pagina' => 'Página de vendas',
        'checkout' => 'Checkout direto',
        'whatsapp' => 'WhatsApp',
        'dm' => 'Direct / Messenger',
        'quiz' => 'Quiz',
    ];

    /** Países da América Latina (para o filtro de região). */
    public const LATAM = ['MX', 'CO', 'AR', 'CL', 'PE', 'EC', 'VE', 'GT', 'BO', 'DO', 'HN', 'PY', 'SV', 'NI', 'CR', 'PA', 'UY', 'PR', 'CU'];

    protected $table = 'pdf_ofertas';

    protected $guarded = ['id'];

    protected $casts = [
        'ativa' => 'boolean',
        'paises' => 'array',
        'preco' => 'decimal:2',
        'preco_usd' => 'decimal:2',
        'pontuacao' => 'decimal:2',
        'inicio_mais_antigo' => 'date',
        'coletado_em' => 'datetime',
        'concorrente_zman' => 'boolean',
    ];

    /**
     * Pontuação de escala do radar low ticket, a mesma do relatório
     * "Criativos campeões do nicho Z-MAN" (20/12):
     *   3 × log2(1 + versões) + 2 × log2(1 + dias no ar)
     *   + 3 se um anúncio ficou entre os 5 primeiros por impressões numa busca (1,5 entre 6 e 15)
     *   + 2 × log2(anunciantes distintos com a mesma oferta).
     * Versões = soma de "N anúncios usam este criativo" (duplicar é sinal de
     * venda); dias limitados a 365.
     */
    public static function pontuacaoEscala(int $versoes, int $dias, ?int $melhorPosicao, int $anunciantes): float
    {
        $pontos = 3 * log(1 + max(0, $versoes), 2) + 2 * log(1 + min(max(0, $dias), 365), 2);
        if ($melhorPosicao !== null && $melhorPosicao > 0) {
            $pontos += $melhorPosicao <= 5 ? 3 : ($melhorPosicao <= 15 ? 1.5 : 0);
        }

        return round($pontos + 2 * log(max(1, $anunciantes), 2), 2);
    }

    /** Faixa de preço em dólar usada no filtro da tela. */
    public static function faixaPreco(?float $usd): ?string
    {
        if ($usd === null) {
            return null;
        }

        return match (true) {
            $usd < 5 => 'ate5',
            $usd < 10 => '5a10',
            $usd <= 30 => '10a30',
            default => 'acima30',
        };
    }

    public function anuncios(): HasMany
    {
        return $this->hasMany(PdfOfertaAnuncio::class, 'pdf_oferta_id');
    }

    /** O clone desta oferta em PDFs Escolhidos, se já foi clonada. */
    public function escolhido(): HasOne
    {
        return $this->hasOne(PdfEscolhido::class, 'pdf_oferta_id');
    }
}
