<?php

namespace App\Support\Time;

use App\Exceptions\BusinessRuleException;
use InvalidArgumentException;

/** Validação de intervalos semanais ("HH:MM") usada por horários de funcionamento e expedientes. */
final class WeekIntervals
{
    public const WEEKDAYS = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

    /**
     * Converte e valida os intervalos de um dia: início < fim e sem sobreposição. Retorna ordenado.
     *
     * @param  list<array{start: string, end: string}>  $intervals
     * @return list<array{0: int, 1: int}>
     */
    public static function parseDay(int $weekday, array $intervals, string $what = 'horários'): array
    {
        $day = self::WEEKDAYS[$weekday];
        $parsed = [];
        foreach ($intervals as $i) {
            try {
                $start = MinuteOfDay::parse($i['start']);
                $end = MinuteOfDay::parse($i['end']);
            } catch (InvalidArgumentException) {
                throw new BusinessRuleException('invalid_time', "Horário inválido em {$day}. Use HH:MM.");
            }
            if ($start >= $end) {
                throw new BusinessRuleException('invalid_interval', "Em {$day}, o fim ({$i['end']}) precisa ser depois do início ({$i['start']}).");
            }
            $parsed[] = [$start, $end];
        }
        usort($parsed, fn ($a, $b) => $a[0] <=> $b[0]);
        for ($k = 1; $k < count($parsed); $k++) {
            if (MinuteOfDay::overlaps($parsed[$k - 1], $parsed[$k])) {
                throw new BusinessRuleException('intervals_overlap', "Os {$what} de {$day} se sobrepõem.");
            }
        }

        return $parsed;
    }

    /**
     * @param  array{0: int, 1: int}  $interval
     * @param  list<array{0: int, 1: int}>  $containers
     */
    public static function insideAny(array $interval, array $containers): bool
    {
        foreach ($containers as $c) {
            if (MinuteOfDay::within($interval, $c)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array{0: int, 1: int}  $i */
    public static function label(array $i): string
    {
        return MinuteOfDay::format($i[0]).'–'.MinuteOfDay::format($i[1]);
    }
}
