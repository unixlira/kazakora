<?php

namespace App\Modules\WhatsApp\Services;

use App\Modules\WhatsApp\Support\Ffmpeg;
use RuntimeException;

/**
 * Vídeo anexado na tela de Conversas que o WhatsApp não aceita (o .mov do
 * iPhone, "video/quicktime", e também webm, mkv, avi) vira MP4 H.264/AAC,
 * o formato que a Meta aceita e o cliente assiste. Caso real 07/12/2026:
 * o Lira tentou duas vezes mandar um .MOV e a Meta recusou ("Param file
 * must be ... video/mp4, video/3gpp"). Até 1280 px de largura para caber no
 * limite de 16 MB de vídeo. Devolve um arquivo temporário; quem chama apaga.
 */
class ConversorDeVideo
{
    public function paraMp4(string $origem): string
    {
        $base = tempnam(sys_get_temp_dir(), 'wa-video-');
        $saida = $base.'.mp4';

        $comando = sprintf(
            '%s -y -loglevel error -i %s -map 0:v:0 -map 0:a:0? -c:v libx264 -preset veryfast -crf 26 -vf %s -pix_fmt yuv420p -c:a aac -b:a 128k -movflags +faststart %s 2>&1',
            escapeshellcmd(Ffmpeg::binario()),
            escapeshellarg($origem),
            escapeshellarg('scale=min(1280\,iw):-2'),
            escapeshellarg($saida),
        );
        exec($comando, $linhas, $codigo);
        @unlink($base);

        if ($codigo !== 0 || ! is_file($saida) || filesize($saida) === 0) {
            @unlink($saida);

            throw new RuntimeException('ffmpeg não converteu o vídeo: '.implode(' ', array_slice($linhas, -3)));
        }

        return $saida;
    }
}
