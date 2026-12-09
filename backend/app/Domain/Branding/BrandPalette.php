<?php

namespace App\Domain\Branding;

use InvalidArgumentException;

/**
 * Paleta da marca derivada da cor principal escolhida pela barbearia.
 *
 * Calculada no servidor para que web, PWA, painel de TV e o futuro app Android
 * usem exatamente as mesmas cores e para garantir contraste legível (WCAG 2.1 AA,
 * razão mínima 4,5:1 para texto) independentemente da cor escolhida.
 */
final class BrandPalette
{
    /** Bordô da identidade BarberVix (logo). */
    public const DEFAULT_COLOR = '#8B1E2D';

    private const MIN_TEXT_CONTRAST = 4.5;

    private const WHITE = '#FFFFFF';

    private const INK = '#1A1512';

    /** Creme da identidade: clareia a marca no tema escuro sem ficar rosado/acinzentado. */
    private const CREAM = '#F5E9D3';

    public static function normalize(string $hex): string
    {
        $hex = strtoupper(trim($hex));
        if (! preg_match('/^#[0-9A-F]{6}$/', $hex)) {
            throw new InvalidArgumentException('Cor inválida: use o formato #RRGGBB.');
        }

        return $hex;
    }

    /**
     * @return array{
     *     base: string, on_base: string, hover: string,
     *     text_light: string, text_dark: string,
     *     soft_light: string, soft_dark: string, contrast_on_base: float,
     *     theme: string, tones: array{light: array<string, string>, dark: array<string, string>}
     * }
     */
    public static function from(string $hex, string $theme = ThemePresets::DEFAULT): array
    {
        $base = self::normalize($hex);
        $tones = ThemePresets::tones($theme);
        $lightSurface = $tones['light']['surface'];
        $darkSurface = $tones['dark']['surface'];
        $onBase = self::contrast($base, self::WHITE) >= self::contrast($base, self::INK) ? self::WHITE : self::INK;
        // Tons médios não chegam a 4,5:1 nem com branco nem com preto: o botão escurece/clareia o mínimo necessário.
        $base = self::adjustUntilReadable($base, $onBase, $onBase === self::WHITE ? '#000000' : '#FFFFFF');

        return [
            // Fundo de botões e destaques.
            'base' => $base,
            // Texto sobre a cor base (branco ou quase preto, o de maior contraste).
            'on_base' => $onBase,
            'hover' => $onBase === self::WHITE ? self::mix($base, '#000000', 0.15) : self::mix($base, '#FFFFFF', 0.15),
            // Cor da marca usada como TEXTO sobre fundo claro / escuro, ajustada até contraste AA.
            // 1.21 (T2): ajustada contra a superfície do tema da barbearia.
            'text_light' => self::adjustUntilReadable($base, $lightSurface, '#000000'),
            'text_dark' => self::adjustUntilReadable($base, $darkSurface, self::CREAM),
            // Fundos suaves (item de menu ativo, seleção).
            'soft_light' => self::mix($base, $lightSurface, 0.88),
            'soft_dark' => self::mix($base, $darkSurface, 0.75),
            'contrast_on_base' => round(self::contrast($base, $onBase), 2),
            // Tons do tema (1.21, T4): fundo, superfícies, linha e textos dos modos claro e escuro.
            'theme' => array_key_exists($theme, array_flip(ThemePresets::keys())) ? $theme : ThemePresets::DEFAULT,
            'tones' => $tones,
        ];
    }

    /** Razão de contraste WCAG entre duas cores (1 a 21). */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function adjustUntilReadable(string $color, string $background, string $towards): string
    {
        for ($step = 0; $step <= 20; $step++) {
            $candidate = self::mix($color, $towards, $step * 0.05);
            if (self::contrast($candidate, $background) >= self::MIN_TEXT_CONTRAST) {
                return $candidate;
            }
        }

        return $towards === '#000000' ? self::INK : $towards;
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = self::rgb($hex);
        $channel = static function (int $v): float {
            $c = $v / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
    }

    /** Mistura $a com $b na proporção $amount (0 = só $a, 1 = só $b). */
    private static function mix(string $a, string $b, float $amount): string
    {
        $ca = self::rgb($a);
        $cb = self::rgb($b);
        $out = '#';
        for ($i = 0; $i < 3; $i++) {
            $out .= sprintf('%02X', (int) round($ca[$i] + ($cb[$i] - $ca[$i]) * $amount));
        }

        return $out;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }
}
