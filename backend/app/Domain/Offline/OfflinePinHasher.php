<?php

namespace App\Domain\Offline;

/** PIN offline: PBKDF2-SHA256 que o aparelho também calcula (WebCrypto) para conferir sem internet. */
final class OfflinePinHasher
{
    public const ITERATIONS = 100_000;

    /** @return array{salt: string, hash: string, iterations: int} */
    public static function make(string $pin): array
    {
        $salt = random_bytes(16);

        return ['salt' => bin2hex($salt), 'hash' => hash_pbkdf2('sha256', $pin, $salt, self::ITERATIONS, 64), 'iterations' => self::ITERATIONS];
    }

    /** O5: recusa repetidos e sequências crescentes/decrescentes. */
    public static function isWeak(string $pin): bool
    {
        if (count(array_unique(str_split($pin))) === 1) {
            return true;
        }
        $digits = array_map('intval', str_split($pin));
        $up = $down = true;
        for ($i = 1; $i < count($digits); $i++) {
            $up = $up && $digits[$i] === ($digits[$i - 1] + 1) % 10;
            $down = $down && $digits[$i] === ($digits[$i - 1] + 9) % 10;
        }

        return $up || $down;
    }
}
