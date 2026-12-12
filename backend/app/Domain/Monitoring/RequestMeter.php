<?php

namespace App\Domain\Monitoring;

use Illuminate\Support\Facades\Cache;

/**
 * 1.40 (M5): contadores por minuto no cache (total, erros 5xx, faixas de tempo e por barbearia).
 * Os percentis saem das faixas: são aproximados ("até X ms"). Nada de rota, IP ou pessoa.
 */
final class RequestMeter
{
    /** Limites superiores das faixas de tempo, em ms (a última é "acima de"). */
    public const BUCKETS = [50, 100, 200, 300, 500, 800, 1200, 2000, 3000, 5000];

    private const TTL = 7200;

    public static function record(float $ms, int $status, ?string $organizationId, ?int $at = null): void
    {
        $m = intdiv($at ?? time(), 60);
        $bucket = count(self::BUCKETS);
        foreach (self::BUCKETS as $i => $limit) {
            if ($ms <= $limit) {
                $bucket = $i;
                break;
            }
        }
        $error = $status >= 500;
        try {
            self::inc("mon:req:{$m}:n");
            self::inc("mon:req:{$m}:h{$bucket}");
            if ($error) {
                self::inc("mon:req:{$m}:e");
            }
            if ($organizationId !== null) {
                self::inc("mon:req:{$m}:o:{$organizationId}:n");
                if ($error) {
                    self::inc("mon:req:{$m}:o:{$organizationId}:e");
                }
            }
        } catch (\Throwable) {
            // Medir nunca derruba a requisição.
        }
    }

    /**
     * Últimos $minutes minutos (o atual incluído), do mais antigo ao mais novo.
     *
     * @return list<array{minute: int, count: int, errors: int}>
     */
    public static function series(int $minutes, ?int $now = null): array
    {
        $end = intdiv($now ?? time(), 60);
        $keys = [];
        for ($m = $end - $minutes + 1; $m <= $end; $m++) {
            $keys[] = "mon:req:{$m}:n";
            $keys[] = "mon:req:{$m}:e";
        }
        $values = Cache::many($keys);
        $out = [];
        for ($m = $end - $minutes + 1; $m <= $end; $m++) {
            $out[] = ['minute' => $m * 60, 'count' => (int) ($values["mon:req:{$m}:n"] ?? 0), 'errors' => (int) ($values["mon:req:{$m}:e"] ?? 0)];
        }

        return $out;
    }

    /**
     * Percentis aproximados (limite da faixa) nos últimos $minutes minutos.
     *
     * @return array{p50_ms: int|null, p95_ms: int|null, over_limit: bool}
     */
    public static function percentiles(int $minutes, ?int $now = null): array
    {
        $end = intdiv($now ?? time(), 60);
        $keys = [];
        for ($m = $end - $minutes + 1; $m <= $end; $m++) {
            for ($b = 0; $b <= count(self::BUCKETS); $b++) {
                $keys[] = "mon:req:{$m}:h{$b}";
            }
        }
        $values = Cache::many($keys);
        $hist = array_fill(0, count(self::BUCKETS) + 1, 0);
        foreach ($values as $key => $v) {
            $hist[(int) substr((string) strrchr($key, 'h'), 1)] += (int) $v;
        }
        $total = array_sum($hist);
        $at = function (float $q) use ($hist, $total): ?int {
            if ($total === 0) {
                return null;
            }
            $acc = 0;
            foreach ($hist as $i => $n) {
                $acc += $n;
                if ($acc >= $q * $total) {
                    return self::BUCKETS[$i] ?? self::BUCKETS[count(self::BUCKETS) - 1];
                }
            }

            return null;
        };

        return ['p50_ms' => $at(0.5), 'p95_ms' => $at(0.95), 'over_limit' => $total > 0 && $hist[count(self::BUCKETS)] >= 0.05 * $total];
    }

    /**
     * Requisições e erros por barbearia nos últimos $minutes minutos.
     *
     * @param  list<string>  $organizationIds
     * @return array<string, array{count: int, errors: int}>
     */
    public static function byOrganization(array $organizationIds, int $minutes, ?int $now = null): array
    {
        $end = intdiv($now ?? time(), 60);
        $keys = [];
        foreach ($organizationIds as $id) {
            for ($m = $end - $minutes + 1; $m <= $end; $m++) {
                $keys[] = "mon:req:{$m}:o:{$id}:n";
                $keys[] = "mon:req:{$m}:o:{$id}:e";
            }
        }
        $values = $keys === [] ? [] : Cache::many($keys);
        $out = [];
        foreach ($organizationIds as $id) {
            $n = $e = 0;
            for ($m = $end - $minutes + 1; $m <= $end; $m++) {
                $n += (int) ($values["mon:req:{$m}:o:{$id}:n"] ?? 0);
                $e += (int) ($values["mon:req:{$m}:o:{$id}:e"] ?? 0);
            }
            if ($n > 0) {
                $out[$id] = ['count' => $n, 'errors' => $e];
            }
        }

        return $out;
    }

    private static function inc(string $key): void
    {
        Cache::add($key, 0, self::TTL);
        Cache::increment($key);
    }
}
