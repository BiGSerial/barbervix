<?php

namespace App\Domain\Units;

/** Opções do cadastro de unidade, com nomes amigáveis, para qualquer interface. */
final class UnitOptions
{
    public const STATES = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA',
        'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    public const RADIUS_MIN = 30;

    public const RADIUS_MAX = 2000;

    public const TIMEZONES = [
        'America/Sao_Paulo' => 'Horário de Brasília (SP, RJ, MG, ES, Sul, GO, DF)',
        'America/Bahia' => 'Bahia',
        'America/Fortaleza' => 'Nordeste (CE, RN, PB, MA, PI)',
        'America/Recife' => 'Pernambuco',
        'America/Maceio' => 'Alagoas e Sergipe',
        'America/Belem' => 'Pará e Amapá',
        'America/Araguaina' => 'Tocantins',
        'America/Manaus' => 'Amazonas',
        'America/Cuiaba' => 'Mato Grosso',
        'America/Campo_Grande' => 'Mato Grosso do Sul',
        'America/Porto_Velho' => 'Rondônia',
        'America/Boa_Vista' => 'Roraima',
        'America/Rio_Branco' => 'Acre',
        'America/Noronha' => 'Fernando de Noronha',
    ];

    /** Como o cliente aparece no painel da TV (regra T2 da 1.5). */
    public const PANEL_NAME_FORMATS = [
        'first_initial' => 'Primeiro nome e inicial (João S.)',
        'first' => 'Só o primeiro nome (João)',
        'initials' => 'Só as iniciais (J. S.)',
    ];

    /** Intervalos possíveis da grade da agenda (minutos). */
    public const SLOT_INTERVALS = [5, 10, 15, 20, 30, 60];

    /** @return array<string, mixed> */
    public static function forForm(): array
    {
        return [
            'timezones' => array_map(
                fn (string $key, string $label) => ['key' => $key, 'label' => $label],
                array_keys(self::TIMEZONES),
                self::TIMEZONES,
            ),
            'states' => self::STATES,
            'checkin_radius' => ['min' => self::RADIUS_MIN, 'max' => self::RADIUS_MAX, 'default' => 150],
            'slot_intervals' => array_map(fn (int $m) => ['value' => $m, 'label' => "De {$m} em {$m} minutos"], self::SLOT_INTERVALS),
            'slot_interval_default' => 15,
            'late_tolerances' => array_map(fn (int $m) => ['value' => $m, 'label' => $m === 0 ? 'Sem tolerância' : "{$m} minutos"], [0, 5, 10, 15, 20, 30, 45, 60]),
            'late_tolerance_default' => 15,
            'panel_name_formats' => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(self::PANEL_NAME_FORMATS), self::PANEL_NAME_FORMATS),
        ];
    }
}
