<?php

namespace App\Support\Time;

use InvalidArgumentException;

/** Horário do dia ("HH:MM", até "24:00") <-> minutos desde 00:00, no fuso da unidade. */
final class MinuteOfDay
{
    public static function parse(string $time): int
    {
        if (! preg_match('/^([01]\d|2[0-4]):([0-5]\d)$/', $time, $m)) {
            throw new InvalidArgumentException("Horário inválido: {$time}");
        }
        $minutes = (int) $m[1] * 60 + (int) $m[2];
        if ($minutes > 1440) {
            throw new InvalidArgumentException("Horário inválido: {$time}");
        }

        return $minutes;
    }

    public static function format(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Intervalos [início, fim) se sobrepõem?
     *
     * @param  array{0: int, 1: int}  $a
     * @param  array{0: int, 1: int}  $b
     */
    public static function overlaps(array $a, array $b): bool
    {
        return $a[0] < $b[1] && $b[0] < $a[1];
    }

    /**
     * @param  array{0: int, 1: int}  $inner
     * @param  array{0: int, 1: int}  $outer
     */
    public static function within(array $inner, array $outer): bool
    {
        return $inner[0] >= $outer[0] && $inner[1] <= $outer[1];
    }
}
