<?php

namespace App\Support\Time;

/**
 * Operações sobre listas de intervalos semiabertos [início, fim) em minutos.
 *
 * @phpstan-type Range array{0: int, 1: int}
 */
final class Intervals
{
    /**
     * Junta e ordena intervalos sobrepostos ou encostados.
     *
     * @param  list<Range>  $ranges
     * @return list<Range>
     */
    public static function merge(array $ranges): array
    {
        $ranges = array_values(array_filter($ranges, fn ($r) => $r[1] > $r[0]));
        usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        foreach ($ranges as $r) {
            $last = count($out) - 1;
            if ($last >= 0 && $r[0] <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $r[1]);
            } else {
                $out[] = $r;
            }
        }

        return $out;
    }

    /**
     * $base menos $remove.
     *
     * @param  list<Range>  $base
     * @param  list<Range>  $remove
     * @return list<Range>
     */
    public static function subtract(array $base, array $remove): array
    {
        $remove = self::merge($remove);
        $out = [];
        foreach (self::merge($base) as [$start, $end]) {
            $cursor = $start;
            foreach ($remove as [$rs, $re]) {
                if ($re <= $cursor || $rs >= $end) {
                    continue;
                }
                if ($rs > $cursor) {
                    $out[] = [$cursor, $rs];
                }
                $cursor = max($cursor, $re);
            }
            if ($cursor < $end) {
                $out[] = [$cursor, $end];
            }
        }

        return $out;
    }

    /** @param  list<Range>  $ranges */
    public static function contains(array $ranges, int $start, int $end): bool
    {
        foreach ($ranges as [$s, $e]) {
            if ($start >= $s && $end <= $e) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<Range>  $ranges */
    public static function overlapsAny(array $ranges, int $start, int $end): bool
    {
        foreach ($ranges as [$s, $e]) {
            if ($start < $e && $end > $s) {
                return true;
            }
        }

        return false;
    }
}
