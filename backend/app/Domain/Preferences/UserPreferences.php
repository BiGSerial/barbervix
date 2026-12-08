<?php

namespace App\Domain\Preferences;

use App\Domain\Navigation\Screen;

/**
 * Preferências de exibição de cada pessoa. Valem em qualquer aparelho porque
 * ficam no servidor. Não são dados sensíveis e não mudam regras de negócio.
 */
final class UserPreferences
{
    public const THEMES = ['system', 'light', 'dark'];

    public const TEXT_SIZES = ['normal', 'large', 'xlarge'];

    public const DENSITIES = ['comfortable', 'compact'];

    public const DEFAULTS = [
        'theme' => 'system',
        'text_size' => 'normal',
        'density' => 'comfortable',
        'start_page' => null,
        'reduce_motion' => false,
    ];

    /**
     * Preferências salvas completadas com os padrões; valores desconhecidos são ignorados.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array{theme: string, text_size: string, density: string, start_page: string|null, reduce_motion: bool}
     */
    public static function resolve(?array $stored): array
    {
        $stored ??= [];

        return [
            'theme' => self::pick($stored['theme'] ?? null, self::THEMES, self::DEFAULTS['theme']),
            'text_size' => self::pick($stored['text_size'] ?? null, self::TEXT_SIZES, self::DEFAULTS['text_size']),
            'density' => self::pick($stored['density'] ?? null, self::DENSITIES, self::DEFAULTS['density']),
            'start_page' => is_string($stored['start_page'] ?? null) && Screen::tryFrom($stored['start_page'])?->canBeStartPage()
                ? $stored['start_page'] : null,
            'reduce_motion' => (bool) ($stored['reduce_motion'] ?? false),
        ];
    }

    /** @return list<string> */
    public static function startPageOptions(): array
    {
        return array_values(array_map(
            fn (Screen $s) => $s->value,
            array_filter(Screen::cases(), fn (Screen $s) => $s->canBeStartPage()),
        ));
    }

    /** @param  list<string>  $allowed */
    private static function pick(mixed $value, array $allowed, string $default): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }
}
