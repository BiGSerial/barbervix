<?php

namespace App\Domain\Products;

use App\Exceptions\BusinessRuleException;

/**
 * Código de barras ou QR code do produto (E2). EAN/UPC/GTIN viram 14 dígitos na chave de busca,
 * para que UPC-A e EAN-13 do mesmo produto se encontrem.
 */
final class Barcode
{
    /** Normaliza o código informado; null quando vazio. Lança invalid_barcode. */
    public static function clean(?string $code): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }
        if (mb_strlen($code) < 3 || mb_strlen($code) > 64 || preg_match('/^[\x21-\x7E]+$/', $code) !== 1) {
            throw self::invalid('Use de 3 a 64 letras, números ou símbolos, sem espaços nem acentos.');
        }
        if (self::isGtin($code) && ! self::checkDigitOk($code)) {
            throw self::invalid('O dígito verificador deste código não confere. Leia de novo ou confira os números.');
        }

        return $code;
    }

    /** Chave de busca: GTIN com 14 dígitos; outros códigos como estão. */
    public static function key(string $code): string
    {
        return self::isGtin($code) ? str_pad($code, 14, '0', STR_PAD_LEFT) : $code;
    }

    /** Chave para uma busca: não lança; texto inválido não encontra nada. */
    public static function lookupKey(string $code): ?string
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 64 || preg_match('/^[\x21-\x7E]+$/', $code) !== 1) {
            return null;
        }

        return self::key($code);
    }

    public static function isGtin(string $code): bool
    {
        return ctype_digit($code) && in_array(strlen($code), [8, 12, 13, 14], true);
    }

    /** Dígito verificador GS1 (módulo 10, pesos 3 e 1 a partir da direita). */
    public static function checkDigitOk(string $code): bool
    {
        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;
        foreach (array_reverse($digits) as $i => $d) {
            $sum += $d * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    private static function invalid(string $message): BusinessRuleException
    {
        return new BusinessRuleException('invalid_barcode', $message, 422, ['barcode' => [$message]]);
    }
}
