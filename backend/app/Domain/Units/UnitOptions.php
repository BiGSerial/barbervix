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

    /** Prazo do check-in do agendado para manter a prioridade (1.18b, R1), em relação ao horário. */
    public const CHECKIN_DEADLINES = [-60, -30, -20, -15, -10, -5, 0, 5, 10, 15, 20, 30];

    /** A partir de quando vale a prioridade do agendado (1.18b). */
    public const APPOINTMENT_PRIORITIES = [
        'from_check_in' => 'Desde o check-in',
        'from_start' => 'A partir do horário marcado',
    ];

    public static function deadlineLabel(int $min): string
    {
        return match (true) {
            $min < 0 => 'Até '.abs($min).' min antes do horário',
            $min === 0 => 'Até o horário marcado',
            default => "Até {$min} min depois do horário",
        };
    }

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
            'checkin_deadlines' => array_map(fn (int $m) => ['value' => $m, 'label' => self::deadlineLabel($m)], self::CHECKIN_DEADLINES),
            'checkin_deadline_default' => -15,
            'appointment_priorities' => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(self::APPOINTMENT_PRIORITIES), self::APPOINTMENT_PRIORITIES),
            'panel_name_formats' => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(self::PANEL_NAME_FORMATS), self::PANEL_NAME_FORMATS),
        ];
    }
}
