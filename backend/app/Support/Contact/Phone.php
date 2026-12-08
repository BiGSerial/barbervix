<?php

namespace App\Support\Contact;

/** Telefone brasileiro normalizado para E.164 (+55 + DDD + número). */
final class Phone
{
    /** Devolve +55DDNNNNNNNN(N) ou null se não for um telefone brasileiro válido. */
    public static function normalize(string $input): ?string
    {
        $digits = preg_replace('/\D/', '', $input) ?? '';
        if (str_starts_with($digits, '55') && in_array(strlen($digits), [12, 13], true)) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '0')) {
            $digits = ltrim($digits, '0');
        }
        if (! in_array(strlen($digits), [10, 11], true) || (int) substr($digits, 0, 2) < 11) {
            return null;
        }
        // Celular (11 dígitos) começa com 9.
        if (strlen($digits) === 11 && $digits[2] !== '9') {
            return null;
        }

        return '+55'.$digits;
    }

    /** +5527999998888 → (27) 99999-8888 */
    public static function format(string $e164): string
    {
        $n = substr($e164, 3);
        $ddd = substr($n, 0, 2);
        $rest = substr($n, 2);
        $split = strlen($rest) === 9 ? 5 : 4;

        return "({$ddd}) ".substr($rest, 0, $split).'-'.substr($rest, $split);
    }
}
