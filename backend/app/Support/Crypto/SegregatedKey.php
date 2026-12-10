<?php

namespace App\Support\Crypto;

use App\Exceptions\BusinessRuleException;
use Illuminate\Encryption\Encrypter;

/**
 * Cifra segredos de terceiros (certificado fiscal, tokens de operadora) com chave própria,
 * separada da APP_KEY: vazamento de uma não abre o outro. AES-256-GCM.
 */
final class SegregatedKey
{
    public static function encrypter(string $configKey, string $envName): Encrypter
    {
        $key = (string) config($configKey);
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : base64_decode($key, true);
        if ($raw === false || strlen($raw) !== 32 || hash_equals((string) config('app.key'), $key)) {
            throw new BusinessRuleException('secret_key_missing', "Chave de proteção ($envName) ausente ou inválida no servidor.", 500);
        }

        return new Encrypter($raw, 'aes-256-gcm');
    }
}
