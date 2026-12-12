<?php

namespace App\Domain\Usage;

use App\Domain\Billing\BillingStatus;
use Illuminate\Support\Facades\Cache;

/**
 * Contadores de consumo por barbearia e por dia (1.38, U2/U3). Ficam no cache e são copiados de
 * hora em hora para organization_usage_daily (CollectUsage). Só números: a marca de "pessoa ativa"
 * é um hash que some do cache em 2 dias (U1).
 */
final class UsageMeter
{
    public const COUNTERS = ['api_requests', 'site_views', 'active_users', 'emails_sent'];

    private const TTL_SECONDS = 3 * 86400;

    public static function hit(string $organizationId, string $counter, int $by = 1): void
    {
        $key = self::key($organizationId, BillingStatus::today()->toDateString(), $counter);
        try {
            Cache::add($key, 0, self::TTL_SECONDS);
            Cache::increment($key, $by);
        } catch (\Throwable) {
            // Medir nunca derruba a requisição (U7: número aproximado).
        }
    }

    /** U2: conta a pessoa uma vez por dia, sem guardar quem é. */
    public static function activeUser(string $organizationId, string $userId): void
    {
        $day = BillingStatus::today()->toDateString();
        $mark = 'usage:seen:'.hash('sha256', $organizationId.'|'.$day.'|'.$userId);
        try {
            if (Cache::add($mark, 1, 2 * 86400)) {
                self::hit($organizationId, 'active_users');
            }
        } catch (\Throwable) {
        }
    }

    public static function read(string $organizationId, string $day, string $counter): int
    {
        return (int) Cache::get(self::key($organizationId, $day, $counter), 0);
    }

    private static function key(string $organizationId, string $day, string $counter): string
    {
        return "usage:{$organizationId}:{$day}:{$counter}";
    }
}
