<?php

namespace App\Domain\Documents;

/** Título/nome do arquivo sem caminho, sem caracteres de controle e sem CPF/CNPJ (1.27). */
final class SafeTitle
{
    public static function from(string $name, string $fallback): string
    {
        $name = (string) preg_replace('/\.(pdf|jpe?g|png|webp|xml|ofx|csv|txt|xlsx)$/i', '', trim($name));
        // CPF/CNPJ primeiro (a máscara usa "." e "/"), depois tira qualquer caminho
        // sequências que parecem CPF/CNPJ (com ou sem máscara, inclusive alfanumérico) viram "documento"
        $patterns = [
            '/\d{3}[.\s-]?\d{3}[.\s-]?\d{3}[.\s-]?\d{2}/', // CPF
            '/[0-9A-Z]{2}\.[0-9A-Z]{3}\.[0-9A-Z]{3}\/[0-9A-Z]{4}-\d{2}/i', // CNPJ com máscara (inclusive alfanumérico)
            '/\b(?=(?:[A-Z]*\d){8})[0-9A-Z]{12}\d{2}\b/i', // CNPJ alfanumérico sem máscara
        ];
        $name = preg_replace($patterns, 'documento', $name) ?? '';
        $name = preg_replace('/\d{9,}/', 'documento', $name) ?? '';
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\p{L}\p{N} ._()-]+/u', ' ', $name) ?? '';
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '', ' .-');

        return mb_substr($name !== '' ? $name : $fallback, 0, 120);
    }
}
