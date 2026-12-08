<?php

namespace App\Domain\Queue;

use App\Exceptions\BusinessRuleException;

/** Nome de exibição escolhido pelo cliente para a chamada no painel (1.12, N1). */
final class DisplayName
{
    public static function clean(?string $value, string $field = 'display_name'): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($value === '') {
            return null;
        }
        if (preg_match("/^[\\p{L}\\p{M}\\p{N} .'\\-]{2,20}$/u", $value) !== 1) {
            $message = 'Nome de exibição: de 2 a 20 letras, números, espaço, ponto, hífen ou apóstrofo.';
            throw new BusinessRuleException('invalid_display_name', $message, 422, [$field => [$message]]);
        }

        return $value;
    }
}
