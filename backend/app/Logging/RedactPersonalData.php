<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Remove dados pessoais de mensagens e contexto de log antes da gravação.
 * Defesa em profundidade: o código não deve logar dados pessoais, mas se logar,
 * e-mails, telefones, CPFs e campos sensíveis conhecidos são mascarados.
 */
final class RedactPersonalData implements ProcessorInterface
{
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'token',
        'email', 'phone', 'cpf', 'tax_id', 'access_token', 'refresh_token', 'client_secret', 'certificate', 'pfx', 'passphrase', 'latitude', 'longitude', 'authorization', 'cookie',
    ];

    private const PATTERNS = [
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[email]',
        '/\b\d{3}\.\d{3}\.\d{3}-\d{2}\b/' => '[cpf]',
        // CNPJ formatado, numérico ou alfanumérico (1.24a)
        '/\b[0-9A-Z]{2}\.[0-9A-Z]{3}\.[0-9A-Z]{3}\/[0-9A-Z]{4}-\d{2}\b/' => '[cnpj]',
        '/(?<!\d)(?:\+?55\s?)?\(?\d{2}\)?\s?9?\d{4}[\s\-]?\d{4}(?!\d)/' => '[telefone]',
        // Sequência solta de 11 dígitos (CPF ou telefone sem formatação).
        '/(?<![\d\-])\d{11}(?![\d\-])/' => '[numero]',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::redactString($record->message),
            context: self::redactArray($record->context),
            extra: self::redactArray($record->extra),
        );
    }

    public static function redactString(string $value): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $value);
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public static function redactArray(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $values[$key] = '[omitido]';
            } elseif (is_array($value)) {
                $values[$key] = self::redactArray($value);
            } elseif (is_string($value)) {
                $values[$key] = self::redactString($value);
            }
        }

        return $values;
    }
}
