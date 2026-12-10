<?php

namespace App\Support\Export;

/** CSV para planilha brasileira: UTF-8 com BOM, ";" e CRLF; células protegidas contra fórmula. */
final class Csv
{
    /** @param  array<int, array<int, string|int|float|null>>  $rows */
    public static function make(array $rows): string
    {
        return "\u{FEFF}".implode("\r\n", array_map(fn (array $r) => implode(';', array_map(fn ($v) => self::cell((string) $v), $r)), $rows))."\r\n";
    }

    /** Aspas quando preciso e neutraliza fórmula (=, +, -, @, tab, CR) para a planilha não executar nada. */
    public static function cell(string $v): string
    {
        if ($v !== '' && (in_array($v[0], ['=', '+', '@', "\t", "\r"], true) || ($v[0] === '-' && ! preg_match('/^-\d/', $v)))) {
            $v = "'".$v;
        }

        return preg_match('/[;"\r\n]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v;
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }
}
