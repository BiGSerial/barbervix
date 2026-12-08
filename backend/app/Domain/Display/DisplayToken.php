<?php

namespace App\Domain\Display;

use Illuminate\Support\Str;

/**
 * Segredos do pareamento da TV (regra T3 da 1.5). O banco guarda só hashes.
 */
final class DisplayToken
{
    public const CODE_TTL_MIN = 10;

    public static function newCode(): string
    {
        return str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    }

    /** HMAC com a chave do app: sem ela, o hash do código não pode ser testado por força bruta fora do servidor. */
    public static function codeHash(string $code): string
    {
        return hash_hmac('sha256', 'display-code|'.$code, (string) config('app.key'));
    }

    public static function newToken(): string
    {
        return Str::random(64);
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }
}
