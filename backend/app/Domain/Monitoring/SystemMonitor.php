<?php

namespace App\Domain\Monitoring;

use App\Models\Organization;
use App\Support\PrivateStorage;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * 1.40: retrato do sistema para o Painel BarberVix. Cada parte é medida à parte: se uma falhar,
 * ela volta como indisponível (null) e as outras continuam. Só números e situações; nada pessoal.
 */
final class SystemMonitor
{
    public const WINDOWS = ['1h' => 1, '24h' => 24, '7d' => 168];

    /** @return array<string, mixed> */
    public function snapshot(string $window = '24h'): array
    {
        $hours = self::WINDOWS[$window] ?? 24;

        return [
            'generated_at' => now()->toIso8601String(),
            'requests' => $this->safe(fn () => $this->requests()),
            'services' => $this->safe(fn () => $this->services()),
            // Servidor e banco mudam devagar e custam mais: 15 s no cache.
            'server' => $this->safe(fn () => Cache::remember('mon:server', 15, fn () => $this->server())),
            'emails' => $this->safe(fn () => $this->emails($hours) + ['window' => $window]),
        ];
    }

    /** @return array<string, mixed> */
    private function requests(): array
    {
        $series = RequestMeter::series(30);
        $last5 = array_slice($series, -5);
        $count = array_sum(array_column($last5, 'count'));
        $errors = array_sum(array_column($last5, 'errors'));
        $orgs = Organization::query()->whereNull('closed_at')->pluck('name', 'id')->all();
        $byOrg = RequestMeter::byOrganization(array_map('strval', array_keys($orgs)), 5);
        uasort($byOrg, fn ($a, $b) => $b['count'] <=> $a['count']);

        return [
            'per_minute' => $series,
            'last_5m' => ['count' => $count, 'per_minute' => round($count / 5, 1), 'errors' => $errors,
                'error_rate' => $count > 0 ? round($errors / $count, 4) : 0] + RequestMeter::percentiles(5),
            'by_organization' => array_map(fn ($id, $v) => ['id' => $id, 'name' => $orgs[$id] ?? '—'] + $v,
                array_keys(array_slice($byOrg, 0, 10, true)), array_slice($byOrg, 0, 10, true)),
        ];
    }

    /** @return array<string, mixed> */
    private function services(): array
    {
        $central = Tenancy::centralDb();

        return [
            'queue' => [
                'pending' => $this->safe(fn () => Queue::size()),
                'failed_24h' => $this->safe(fn () => $central->table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count()),
                'failed_total' => $this->safe(fn () => $central->table('failed_jobs')->count()),
            ],
            'scheduler' => Heartbeat::status('scheduler'),
            'worker' => Heartbeat::status('worker'),
            'realtime' => $this->realtime(),
        ];
    }

    /**
     * M9: o Reverb responde à API dele? Devolve também quantas conexões abertas há.
     *
     * @return array{configured: bool, alive: bool|null, connections: int|null}
     */
    private function realtime(): array
    {
        if (config('broadcasting.default') !== 'reverb') {
            return ['configured' => false, 'alive' => null, 'connections' => null];
        }
        try {
            $broadcaster = Broadcast::connection('reverb');
            if (! $broadcaster instanceof PusherBroadcaster) {
                return ['configured' => true, 'alive' => null, 'connections' => null];
            }
            $result = $broadcaster->getPusher()->get('/connections');
            $connections = is_object($result) && isset($result->connections) ? (int) $result->connections : null;

            return ['configured' => true, 'alive' => true, 'connections' => $connections];
        } catch (\Throwable) {
            return ['configured' => true, 'alive' => false, 'connections' => null];
        }
    }

    /** @return array<string, mixed> */
    private function server(): array
    {
        $root = $this->storageRoot();
        $central = Tenancy::centralDb();
        $tenantDbs = Organization::query()->whereNotNull('database_name')->pluck('database_name')->map(fn ($n) => (string) $n)->all();
        $latest = $central->table('organization_usage_daily')->whereNotNull('storage_bytes')
            ->whereRaw('day = (select max(u2.day) from organization_usage_daily u2 where u2.organization_id = organization_usage_daily.organization_id and u2.storage_bytes is not null)');

        return [
            'cpu' => $this->safe(function () {
                $load = sys_getloadavg();
                $cores = $this->cores();

                return $load === false ? null : ['load_1m' => round($load[0], 2), 'load_5m' => round($load[1], 2), 'load_15m' => round($load[2], 2), 'cores' => $cores,
                    'usage' => $cores ? min(1, round($load[0] / $cores, 3)) : null];
            }),
            'memory' => $this->safe(fn () => $this->memory()),
            'disk' => $root === null ? ['kind' => 'remote'] : $this->safe(function () use ($root) {
                $total = @disk_total_space($root);
                $free = @disk_free_space($root);

                return $total === false || $free === false ? null : ['kind' => 'local', 'total_bytes' => (int) $total, 'free_bytes' => (int) $free, 'used_bytes' => (int) ($total - $free)];
            }),
            'files_bytes' => $this->safe(fn () => (int) (clone $latest)->sum('storage_bytes')),
            'files_measured_on' => $this->safe(fn () => (clone $latest)->max('day')),
            'database' => $this->safe(function () use ($central, $tenantDbs) {
                if ($central->getDriverName() !== 'pgsql') {
                    return null;
                }
                $main = (int) $central->selectOne('select pg_database_size(current_database()) as b')->b;
                $tenants = $tenantDbs === [] ? 0 : (int) $central->selectOne(
                    'select coalesce(sum(pg_database_size(datname)), 0) as b from pg_database where datname = any(?::text[])',
                    ['{'.implode(',', array_map(fn ($n) => '"'.str_replace('"', '', $n).'"', $tenantDbs)).'}'],
                )->b;

                return ['central_bytes' => $main, 'tenants_bytes' => $tenants, 'tenant_databases' => count($tenantDbs), 'total_bytes' => $main + $tenants];
            }),
            'redis' => $this->safe(function () {
                if (! in_array('redis', [config('cache.default'), config('queue.default')], true)) {
                    return null;
                }
                $info = Redis::connection()->command('info', ['memory']);
                $mem = is_array($info) ? ($info['Memory'] ?? $info) : [];

                return ['used_bytes' => (int) ($mem['used_memory'] ?? 0), 'max_bytes' => (int) ($mem['maxmemory'] ?? 0) ?: null];
            }),
        ];
    }

    /** @return array<string, mixed> */
    private function emails(int $hours): array
    {
        $since = now()->subHours($hours);
        $q = fn () => Tenancy::centralDb()->table('mail_deliveries')->where('requested_at', '>=', $since);
        $counts = array_fill_keys(MailTracker::STATUSES, 0);
        foreach ($q()->selectRaw('status, count(*) as n')->groupBy('status')->get() as $row) {
            $counts[(string) $row->status] = (int) $row->n;
        }
        $total = array_sum($counts);
        $timing = $q()->selectRaw(<<<'SQL'
            percentile_cont(0.5) within group (order by extract(epoch from sent_at - requested_at)) filter (where sent_at is not null) as queue_p50,
            percentile_cont(0.95) within group (order by extract(epoch from sent_at - requested_at)) filter (where sent_at is not null) as queue_p95,
            percentile_cont(0.5) within group (order by send_ms) filter (where send_ms is not null) as api_p50,
            percentile_cont(0.95) within group (order by send_ms) filter (where send_ms is not null) as api_p95,
            percentile_cont(0.5) within group (order by extract(epoch from delivered_at - sent_at)) filter (where delivered_at is not null) as delivery_p50,
            percentile_cont(0.95) within group (order by extract(epoch from delivered_at - sent_at)) filter (where delivered_at is not null) as delivery_p95
            SQL)->first();
        $num = fn ($v, int $mul = 1) => $v === null ? null : (int) round((float) $v * $mul);
        $orgNames = Organization::query()->pluck('name', 'id');
        $byOrg = $q()->selectRaw("organization_id, count(*) as n, count(*) filter (where status = 'bounced') as bounced, count(*) filter (where status = 'failed') as failed")
            ->groupBy('organization_id')->orderByDesc('n')->limit(10)->get()
            ->map(fn ($r) => ['id' => $r->organization_id, 'name' => $r->organization_id === null ? 'BarberVix (plataforma)' : ($orgNames[$r->organization_id] ?? 'Barbearia excluída'),
                'count' => (int) $r->n, 'bounced' => (int) $r->bounced, 'failed' => (int) $r->failed])->all();
        $recent = $q()->orderByDesc('requested_at')->limit(20)->get()->map(fn ($r) => [
            'id' => $r->id, 'kind' => $r->kind, 'organization' => $r->organization_id === null ? 'BarberVix' : ($orgNames[$r->organization_id] ?? 'Barbearia excluída'),
            'status' => $r->status, 'attempts' => (int) $r->attempts,
            'requested_at' => $this->iso($r->requested_at), 'sent_at' => $this->iso($r->sent_at), 'send_ms' => $r->send_ms === null ? null : (int) $r->send_ms,
            'delivered_at' => $this->iso($r->delivered_at), 'bounced_at' => $this->iso($r->bounced_at), 'failed_at' => $this->iso($r->failed_at),
            'detail' => $r->bounce_description ?? $r->failure,
        ])->all();

        return [
            'total' => $total,
            'by_status' => $counts,
            'bounce_rate' => $total > 0 ? round($counts['bounced'] / $total, 4) : 0,
            'timing' => [
                // pedido → aceito pelo provedor (espera na fila + chamada), em segundos
                'queue_p50_s' => $num($timing->queue_p50 ?? null), 'queue_p95_s' => $num($timing->queue_p95 ?? null),
                // só a chamada à API do provedor, em ms
                'api_p50_ms' => $num($timing->api_p50 ?? null), 'api_p95_ms' => $num($timing->api_p95 ?? null),
                // aceito → entregue (só quando o provedor confirmar a entrega), em segundos
                'delivery_p50_s' => $num($timing->delivery_p50 ?? null), 'delivery_p95_s' => $num($timing->delivery_p95 ?? null),
            ],
            'delivery_confirmation' => false, // M3: a KingHost hoje só avisa devolução; entrega confirmada fica pendente
            'webhook_configured' => (string) config('monitoring.kinghost_webhook_token') !== '',
            'by_organization' => $byOrg,
            'recent' => $recent,
        ];
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->toIso8601String();
    }

    private function storageRoot(): ?string
    {
        $disk = (array) config('filesystems.disks.'.PrivateStorage::diskName());

        return ($disk['driver'] ?? null) === 'local' && is_string($disk['root'] ?? null) ? $disk['root'] : null;
    }

    private function cores(): ?int
    {
        $info = @file_get_contents('/proc/cpuinfo');

        return is_string($info) ? max(1, substr_count($info, "\nprocessor") + (str_starts_with($info, 'processor') ? 1 : 0)) : null;
    }

    /** @return array{total_bytes: int, available_bytes: int, used_bytes: int}|null */
    private function memory(): ?array
    {
        $info = @file_get_contents('/proc/meminfo');
        if (! is_string($info) || ! preg_match('/MemTotal:\s+(\d+)/', $info, $t) || ! preg_match('/MemAvailable:\s+(\d+)/', $info, $a)) {
            return null;
        }

        return ['total_bytes' => (int) $t[1] * 1024, 'available_bytes' => (int) $a[1] * 1024, 'used_bytes' => ((int) $t[1] - (int) $a[1]) * 1024];
    }

    private function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
