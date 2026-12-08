<?php

namespace App\Support;

/** Rateio de centavos pelo maior resto (ADR-0005): a soma das partes é exatamente o total. */
final class Allocation
{
    /**
     * @param  array<array-key, int>  $weights  pesos não negativos
     * @return array<array-key, int> partes com as mesmas chaves
     */
    public static function largestRemainder(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($total <= 0 || $sum <= 0) {
            return array_map(fn () => 0, $weights);
        }
        $parts = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            $exact = $total * $weight;
            $parts[$key] = intdiv($exact, $sum);
            $remainders[$key] = $exact % $sum;
        }
        $left = $total - array_sum($parts);
        // Maior resto primeiro; empate pela ordem original (estável).
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => $remainders[$b] <=> $remainders[$a]);
        foreach (array_slice($order, 0, $left) as $key) {
            $parts[$key]++;
        }

        return $parts;
    }
}
