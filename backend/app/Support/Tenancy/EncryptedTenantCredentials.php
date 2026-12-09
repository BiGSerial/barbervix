<?php

namespace App\Support\Tenancy;

use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Str;

/**
 * Senhas cifradas (AES-256-GCM) no banco central com TENANT_CREDENTIALS_KEY, nunca com a APP_KEY
 * (ADR-0009). Sem a chave, falha fechado.
 */
final class EncryptedTenantCredentials implements TenantCredentials
{
    /** @return array{username: string, password: string} */
    public function for(Organization $organization): array
    {
        $row = Tenancy::centralDb()->table('tenant_credentials')->where('organization_id', $organization->id)->first();
        if ($row === null) {
            throw new BusinessRuleException('tenant_credentials_missing', 'Banco da barbearia sem credenciais.', 500);
        }

        return ['username' => (string) $row->username, 'password' => $this->decrypt((string) $row->secret)];
    }

    /** @return array{username: string, password: string} */
    public function create(Organization $organization): array
    {
        $existing = Tenancy::centralDb()->table('tenant_credentials')->where('organization_id', $organization->id)->first();
        if ($existing !== null) { // provisionamento repetido: reaproveita
            return ['username' => (string) $existing->username, 'password' => $this->decrypt((string) $existing->secret)];
        }
        $username = TenantDatabase::nameFor($organization);
        $password = Str::password(40, symbols: false);
        Tenancy::centralDb()->table('tenant_credentials')->insert([
            'organization_id' => $organization->id, 'username' => $username, 'secret' => $this->encrypter()->encryptString($password),
            'rotated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['username' => $username, 'password' => $password];
    }

    public function rotate(Organization $organization): string
    {
        $password = Str::password(40, symbols: false);
        Tenancy::centralDb()->table('tenant_credentials')->where('organization_id', $organization->id)
            ->update(['secret' => $this->encrypter()->encryptString($password), 'rotated_at' => now(), 'updated_at' => now()]);

        return $password;
    }

    public function forget(Organization $organization): void
    {
        Tenancy::centralDb()->table('tenant_credentials')->where('organization_id', $organization->id)->delete();
    }

    /** Recifra todas as senhas com a chave atual, lendo com a anterior (rotação da chave). */
    public function rekey(): int
    {
        $previous = self::makeEncrypter((string) config('tenancy.previous_credentials_key'));
        $count = 0;
        foreach (Tenancy::centralDb()->table('tenant_credentials')->get() as $row) {
            $plain = $previous->decryptString((string) $row->secret);
            Tenancy::centralDb()->table('tenant_credentials')->where('organization_id', $row->organization_id)
                ->update(['secret' => $this->encrypter()->encryptString($plain), 'updated_at' => now()]);
            $count++;
        }

        return $count;
    }

    private function decrypt(string $secret): string
    {
        return $this->encrypter()->decryptString($secret);
    }

    private function encrypter(): Encrypter
    {
        return self::makeEncrypter((string) config('tenancy.credentials_key'));
    }

    private static function makeEncrypter(string $key): Encrypter
    {
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : false;
        if ($raw === false || strlen($raw) !== 32 || hash_equals((string) config('app.key'), $key)) {
            throw new BusinessRuleException('tenant_key_missing', 'Chave das credenciais dos bancos ausente ou inválida.', 500);
        }

        return new Encrypter($raw, 'aes-256-gcm');
    }
}
