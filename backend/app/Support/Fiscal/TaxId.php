<?php

namespace App\Support\Fiscal;

/**
 * CPF e CNPJ (contabil.md §1). Texto, nunca número: o CNPJ alfanumérico (IN RFB 2.229/2024,
 * vigente a partir de julho de 2026) tem letras nas 12 primeiras posições e dígitos verificadores
 * numéricos calculados com o valor ASCII − 48 de cada caractere. Validar dígitos não comprova a
 * identidade da pessoa ou da empresa.
 */
final class TaxId
{
    public const CPF = 'cpf';

    public const CNPJ = 'cnpj';

    /** Tira pontuação e espaços; letras em maiúsculas. */
    public static function normalize(string $raw): string
    {
        return strtoupper((string) preg_replace('/[\s.\-\/]/', '', trim($raw)));
    }

    /** Tipo pelo formato normalizado: 11 dígitos = CPF; 14 posições alfanuméricas = CNPJ. */
    public static function detect(string $normalized): ?string
    {
        return match (true) {
            (bool) preg_match('/^\d{11}$/', $normalized) => self::CPF,
            (bool) preg_match('/^[0-9A-Z]{12}\d{2}$/', $normalized) => self::CNPJ,
            default => null,
        };
    }

    public static function isValid(string $type, string $normalized): bool
    {
        return match ($type) {
            self::CPF => self::isValidCpf($normalized),
            self::CNPJ => self::isValidCnpj($normalized),
            default => false,
        };
    }

    public static function isValidCpf(string $d): bool
    {
        if (! preg_match('/^\d{11}$/', $d) || preg_match('/^(\d)\1{10}$/', $d)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $d[$i] * ($t + 1 - $i);
            }
            $dv = ((10 * $sum) % 11) % 10;
            if ((int) $d[$t] !== $dv) {
                return false;
            }
        }

        return true;
    }

    public static function isValidCnpj(string $v): bool
    {
        if (! preg_match('/^[0-9A-Z]{12}\d{2}$/', $v) || preg_match('/^(.)\1{13}$/', $v)) {
            return false;
        }

        return substr($v, 12, 2) === self::cnpjCheckDigits(substr($v, 0, 12));
    }

    /** Dígitos verificadores do CNPJ (numérico ou alfanumérico) para as 12 primeiras posições. */
    public static function cnpjCheckDigits(string $base12): string
    {
        $dv = '';
        foreach ([[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]] as $weights) {
            $chars = $base12.$dv;
            $sum = 0;
            foreach ($weights as $i => $w) {
                $sum += (ord($chars[$i]) - 48) * $w;
            }
            $rest = $sum % 11;
            $dv .= (string) ($rest < 2 ? 0 : 11 - $rest);
        }

        return $dv;
    }

    public static function format(string $type, string $v): string
    {
        return $type === self::CPF
            ? substr($v, 0, 3).'.'.substr($v, 3, 3).'.'.substr($v, 6, 3).'-'.substr($v, 9, 2)
            : substr($v, 0, 2).'.'.substr($v, 2, 3).'.'.substr($v, 5, 3).'/'.substr($v, 8, 4).'-'.substr($v, 12, 2);
    }

    /**
     * Máscara para exibição sem a permissão de leitura integral (LGPD): CPF mostra só o miolo,
     * CNPJ só a raiz inicial e a filial.
     */
    public static function mask(string $type, string $v): string
    {
        return $type === self::CPF
            ? '***.'.substr($v, 3, 3).'.'.substr($v, 6, 3).'-**'
            : substr($v, 0, 2).'.***.***/'.substr($v, 8, 4).'-**';
    }

    public static function label(string $type): string
    {
        return $type === self::CPF ? 'CPF' : 'CNPJ';
    }
}
