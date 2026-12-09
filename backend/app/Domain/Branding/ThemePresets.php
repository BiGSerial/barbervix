<?php

namespace App\Domain\Branding;

/**
 * Temas de fundo da barbearia (1.21, T1). Lista fechada: nenhuma cor de fundo livre, para o contraste
 * AA ficar garantido (testado em ThemeTest). Os tons do Clássico batem com o CSS padrão do web.
 */
final class ThemePresets
{
    public const DEFAULT = 'classic';

    private const KEYS = ['bg', 'surface', 'surface_2', 'line', 'ink', 'muted'];

    /** @var array<string, array{label: string, light: list<string>, dark: list<string>}> */
    private const THEMES = [
        'classic' => ['label' => 'Clássico', 'light' => ['#F8F4EC', '#FFFDF9', '#F1EBDF', '#E6DDCC', '#1A1512', '#6B6156'], 'dark' => ['#0E0B0A', '#1A1613', '#241E1A', '#342B25', '#F3E9D8', '#B3A795']],
        'graphite' => ['label' => 'Grafite', 'light' => ['#F4F5F6', '#FFFFFF', '#ECEEF0', '#DCDFE3', '#15181C', '#5B636D'], 'dark' => ['#0B0D10', '#15181C', '#1E2227', '#2C3138', '#EEF1F4', '#A3ABB5']],
        'navy' => ['label' => 'Azul noite', 'light' => ['#F2F5F9', '#FFFFFF', '#E8EEF5', '#D5DFEA', '#0F1A2A', '#536175'], 'dark' => ['#070C16', '#0F1726', '#172133', '#243149', '#E8EEF8', '#9EACC2']],
        'wood' => ['label' => 'Madeira', 'light' => ['#F6EFE6', '#FFFAF3', '#EEE2D2', '#E0CFB9', '#24170E', '#6E5A48'], 'dark' => ['#120C08', '#1D140E', '#281C14', '#3A2A1E', '#F1E3D0', '#BBA58C']],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::THEMES);
    }

    public static function label(string $theme): string
    {
        return self::THEMES[$theme]['label'] ?? self::THEMES[self::DEFAULT]['label'];
    }

    /** @return array{light: array<string, string>, dark: array<string, string>} */
    public static function tones(string $theme): array
    {
        $t = self::THEMES[$theme] ?? self::THEMES[self::DEFAULT];

        return ['light' => array_combine(self::KEYS, $t['light']), 'dark' => array_combine(self::KEYS, $t['dark'])];
    }

    /** @return list<array{value: string, label: string, swatch: list<string>}> */
    public static function options(): array
    {
        return array_map(fn (string $k) => [
            'value' => $k, 'label' => self::THEMES[$k]['label'],
            'swatch' => [self::THEMES[$k]['light'][0], self::THEMES[$k]['light'][2], self::THEMES[$k]['dark'][1], self::THEMES[$k]['dark'][0]],
        ], self::keys());
    }
}
