<?php

namespace App\Support\Images;

use App\Exceptions\BusinessRuleException;
use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Regrava imagens enviadas como JPEG (1.19b P2; 1.35). Nunca guarda o arquivo como veio: a imagem é
 * decodificada e desenhada de novo, o que descarta EXIF, GPS, aparelho e qualquer conteúdo escondido.
 */
final class ImageSanitizer
{
    /** Quadrado central (fotos de rosto). */
    public static function square(UploadedFile $file, int $side): string
    {
        $source = self::decode($file);
        $width = imagesx($source);
        $height = imagesy($source);
        $crop = min($width, $height);
        $out = min($side, $crop);

        return self::draw($source, $out, $out, intdiv($width - $crop, 2), intdiv($height - $crop, 2), $crop, $crop);
    }

    /** Reduz para caber em largura x altura, mantendo a proporção (banners). */
    public static function fit(UploadedFile $file, int $maxWidth, int $maxHeight): string
    {
        $source = self::decode($file);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $maxWidth / $width, $maxHeight / $height);

        return self::draw($source, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), 0, 0, $width, $height);
    }

    private static function draw(GdImage $source, int $outW, int $outH, int $x, int $y, int $w, int $h): string
    {
        $canvas = imagecreatetruecolor(max(1, $outW), max(1, $outH));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255)); // fundo para PNG transparente
        imagecopyresampled($canvas, $source, 0, 0, $x, $y, $outW, $outH, $w, $h);
        ob_start();
        imagejpeg($canvas, null, 85);

        return (string) ob_get_clean();
    }

    private static function decode(UploadedFile $file): GdImage
    {
        $contents = (string) file_get_contents($file->getRealPath());
        $source = @imagecreatefromstring($contents);
        if (! $source instanceof GdImage) {
            throw new BusinessRuleException('invalid_image', 'Não conseguimos ler esta imagem. Envie PNG, JPG ou WebP.', 422);
        }

        return self::applyOrientation($source, $contents);
    }

    /** Foto de celular "deitada": gira conforme o EXIF antes de descartá-lo. */
    private static function applyOrientation(GdImage $image, string $contents): GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($contents, "\xFF\xD8")) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($contents));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }
}
