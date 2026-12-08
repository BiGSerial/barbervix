<?php

namespace App\Domain\Commission;

use App\Exceptions\BusinessRuleException;

/** Confere a assinatura desenhada: PNG de até 200 KB, tamanho razoável e com traço (1.14, R10). */
final class SignatureImage
{
    public const MAX_BYTES = 200 * 1024;

    /** @return string base64 do PNG (sem o prefixo data:) */
    public static function clean(string $dataUrl): string
    {
        $raw = preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m) === 1 ? base64_decode($m[1], true) : false;
        if ($raw === false || strlen($raw) > self::MAX_BYTES || ! str_starts_with($raw, "\x89PNG\r\n\x1a\n")) {
            throw self::invalid();
        }
        $size = @getimagesizefromstring($raw);
        $image = @imagecreatefromstring($raw);
        if ($size === false || $size[0] < 100 || $size[1] < 40 || $size[0] > 2000 || $size[1] > 1000 || $image === false) {
            throw self::invalid();
        }
        if (self::inkPixels($image, $size[0], $size[1]) < 30) {
            throw new BusinessRuleException('signature_required', 'Desenhe sua assinatura no quadro.', 422, ['signature' => ['Assinatura em branco.']]);
        }

        return base64_encode($raw); // reencoda: descarta qualquer coisa fora do PNG decodificado
    }

    /** Conta pixels com tinta (opacos e escuros) numa amostra de pontos. */
    private static function inkPixels(\GdImage $image, int $w, int $h): int
    {
        $ink = 0;
        $step = max(1, (int) floor(min($w, $h) / 120));
        for ($x = 0; $x < $w; $x += $step) {
            for ($y = 0; $y < $h; $y += $step) {
                $index = imagecolorat($image, $x, $y);
                if ($index === false) {
                    continue;
                }
                $c = imagecolorsforindex($image, $index);
                if ($c['alpha'] < 100 && ($c['red'] + $c['green'] + $c['blue']) < 600) {
                    $ink++;
                }
            }
        }

        return $ink;
    }

    private static function invalid(): BusinessRuleException
    {
        return new BusinessRuleException('invalid_signature_image', 'Não conseguimos ler a assinatura. Limpe e desenhe de novo.', 422, ['signature' => ['Imagem inválida.']]);
    }
}
