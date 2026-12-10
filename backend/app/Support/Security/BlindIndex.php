<?php

namespace App\Support\Security;

use RuntimeException;

/**
 * Índice cego (HMAC-SHA256) para localizar registros por dados pessoais cifrados
 * (e-mail, telefone) sem guardá-los em texto claro. Usa chave própria, separada
 * da APP_KEY, para que o vazamento de uma não comprometa a outra.
 */
final class BlindIndex
{
    private string $key;

    public function __construct(?string $base64Key)
    {
        $key = $base64Key ? base64_decode($base64Key, true) : false;

        if ($key === false || strlen($key) < 32) {
            throw new RuntimeException('BLIND_INDEX_KEY ausente ou inválida (mínimo 32 bytes em base64).');
        }

        $this->key = $key;
    }

    public function email(string $email): string
    {
        return $this->hash('email', self::normalizeEmail($email));
    }

    /** @param  string  $phone  já normalizado (E.164) */
    public function phone(string $phone): string
    {
        return $this->hash('phone', $phone);
    }

    /**
     * CPF/CNPJ já normalizado (TaxId::normalize). Segregado por organização e tipo de documento
     * (contabil.md §1): o mesmo CPF em duas barbearias gera hashes diferentes.
     */
    public function taxId(string $organizationId, string $type, string $normalized): string
    {
        return $this->hash('tax_id:'.$type.':'.$organizationId, $normalized);
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function hash(string $domain, string $value): string
    {
        // Prefixo de domínio evita que o mesmo valor gere o mesmo hash em contextos diferentes.
        return hash_hmac('sha256', $domain.'|'.$value, $this->key);
    }
}
