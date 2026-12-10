<?php

namespace App\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** QR Code gerado no servidor (SVG em data URI): o navegador só exibe, sem biblioteca nem serviço externo. */
final class QrSvg
{
    public static function dataUri(?string $text, int $size = 240): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd)))->writeString($text);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
