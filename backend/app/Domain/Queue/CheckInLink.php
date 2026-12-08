<?php

namespace App\Domain\Queue;

use App\Models\Appointment;
use Carbon\CarbonImmutable;

/**
 * Link de check-in do agendamento: id + validade, assinados com HMAC (chave do app).
 * Não carrega dado pessoal; quem tem o link só consegue avisar que chegou.
 */
final class CheckInLink
{
    public static function token(Appointment $appointment): string
    {
        // Vale até o fim do dia local do horário.
        $expires = CarbonImmutable::instance($appointment->starts_at)->setTimezone($appointment->unit->timezone)->endOfDay()->getTimestamp();
        $payload = $appointment->id.'.'.$expires;

        return self::b64($payload).'.'.self::b64(self::sign($payload));
    }

    /** @return array{appointment_id: string, expires: int}|null  null = inválido ou vencido */
    public static function verify(string $token, ?int $now = null): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        $payload = self::unb64($parts[0]);
        $signature = self::unb64($parts[1]);
        if ($payload === null || $signature === null || ! hash_equals(self::sign($payload), $signature)) {
            return null;
        }
        [$id, $expires] = array_pad(explode('.', $payload, 2), 2, '');
        if (! preg_match('/^[0-9a-f-]{36}$/', $id) || ! ctype_digit($expires) || (int) $expires < ($now ?? time())) {
            return null;
        }

        return ['appointment_id' => $id, 'expires' => (int) $expires];
    }

    private static function sign(string $payload): string
    {
        $key = (string) config('app.key');

        return hash_hmac('sha256', 'checkin|'.$payload, $key, true);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }
}
