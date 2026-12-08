<?php

namespace App\Support;

/** Dinheiro sempre em centavos (inteiro). Formatação pt-BR para exibição. */
final class Money
{
    public static function format(int $cents): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);
        $text = 'R$ '.number_format(intdiv($abs, 100), 0, ',', '.').','.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

        return $negative ? '-'.$text : $text;
    }
}
