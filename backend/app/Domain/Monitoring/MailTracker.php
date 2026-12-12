<?php

namespace App\Domain\Monitoring;

use App\Logging\RedactPersonalData;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * 1.40 (M1–M4): registra a linha do tempo de cada e-mail transacional no banco central.
 * Medir nunca impede o envio: qualquer falha aqui é engolida.
 */
final class MailTracker
{
    public const STATUSES = ['requested', 'sent', 'delivered', 'bounced', 'failed'];

    /** @var array<string, float> início da chamada ao provedor, por e-mail (mesmo processo do worker) */
    private static array $started = [];

    /** M1: pedido de envio (quando o e-mail entra na fila, depois do commit). */
    public static function requested(string $id, ?string $organizationId, string $kind): void
    {
        self::safely(fn () => DB::afterCommit(fn () => self::safely(fn () => Tenancy::centralDb()->table('mail_deliveries')->insertOrIgnore([
            'id' => $id, 'organization_id' => $organizationId, 'kind' => mb_substr($kind, 0, 60),
            'mailer' => mb_substr((string) config('mail.default'), 0, 30), 'status' => 'requested', 'requested_at' => now(),
        ]))));
    }

    public static function attempt(string $id): void
    {
        self::$started[$id] = hrtime(true) / 1e6;
        self::safely(fn () => Tenancy::centralDb()->table('mail_deliveries')->where('id', $id)->increment('attempts'));
    }

    /** M2: aceito pelo provedor (o id dele, se houver, liga ao aviso de entrega). */
    public static function sent(string $id, ?string $providerMessageId): void
    {
        $ms = isset(self::$started[$id]) ? (int) round(hrtime(true) / 1e6 - self::$started[$id]) : null;
        unset(self::$started[$id]);
        self::safely(fn () => Tenancy::centralDb()->table('mail_deliveries')->where('id', $id)->whereIn('status', ['requested', 'failed'])->update([
            'status' => 'sent', 'sent_at' => now(), 'send_ms' => $ms, 'failed_at' => null, 'failure' => null,
            'provider_message_id' => $providerMessageId === null ? null : mb_substr(trim($providerMessageId, '<> '), 0, 80),
        ]));
    }

    /** M4: desistimos (recusa definitiva ou tentativas esgotadas). Motivo sem dado pessoal. */
    public static function failed(string $id, \Throwable $e): void
    {
        unset(self::$started[$id]);
        self::safely(fn () => Tenancy::centralDb()->table('mail_deliveries')->where('id', $id)->where('status', 'requested')->update([
            'status' => 'failed', 'failed_at' => now(), 'failure' => mb_substr(RedactPersonalData::redactString($e->getMessage()), 0, 200),
        ]));
    }

    /** M3: devolução avisada pela KingHost. Devolve false se o id não for nosso. */
    public static function bounced(string $id, string $code, string $description): bool
    {
        return (bool) self::safely(fn () => Tenancy::centralDb()->table('mail_deliveries')->where('id', $id)->update([
            'status' => 'bounced', 'bounced_at' => now(),
            'bounce_code' => mb_substr($code, 0, 20) ?: null,
            'bounce_description' => mb_substr(RedactPersonalData::redactString($description), 0, 200) ?: null,
        ]));
    }

    private static function safely(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
