<?php

namespace App\Domain\Monitoring;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/** 1.40 (M9): sinal de vida do agendador e do worker da fila (gravado a cada minuto). */
final class Heartbeat
{
    public const SERVICES = ['scheduler', 'worker'];

    public static function beat(string $service): void
    {
        Cache::put("mon:hb:{$service}", now()->getTimestamp(), 86400);
    }

    /** @return array{alive: bool, last_seen: string|null} */
    public static function status(string $service): array
    {
        $ts = Cache::get("mon:hb:{$service}");
        if (! is_numeric($ts)) {
            return ['alive' => false, 'last_seen' => null];
        }
        $at = CarbonImmutable::createFromTimestamp((int) $ts);

        return ['alive' => $at->diffInSeconds(now(), true) <= (int) config('monitoring.heartbeat_stale_seconds', 180), 'last_seen' => $at->toIso8601String()];
    }
}
