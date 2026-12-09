<?php

namespace App\Domain\Products;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockMovement;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Previsão de reposição e conferência por profissional (1.20b, P1–P3). Estimativas, não regra de estoque. */
final class RestockForecast
{
    public const DAYS = 30;

    public const RESTOCK_WITHIN = 7;

    /** Tipos que contam como saída (devoluções descontam). */
    public const OUTFLOW = [StockMovement::SALE, StockMovement::SALE_RETURN, StockMovement::STAFF_USE, StockMovement::STAFF_RETURN, StockMovement::LOSS];

    public static function since(): CarbonImmutable
    {
        return CarbonImmutable::now()->subDays(self::DAYS);
    }

    /**
     * P1: ritmo de saída e quanto o saldo dura.
     *
     * @return array{out: int, per_day_label: string|null, days_left: int|null, label: string, restock: bool}
     */
    public static function forUnit(Product $product, Unit $unit, int $quantity, int $min): array
    {
        $out = -(int) StockMovement::query()->where('product_id', $product->id)->where('unit_id', $unit->id)
            ->whereIn('kind', self::OUTFLOW)->where('created_at', '>=', self::since())->sum('quantity');
        $low = ProductStock::level($quantity, $min) !== null;
        if ($out <= 0) {
            return ['out' => 0, 'per_day_label' => null, 'days_left' => null, 'label' => 'Sem saída nos últimos '.self::DAYS.' dias.', 'restock' => $low];
        }
        $days = intdiv($quantity * self::DAYS, $out);
        $perDay = number_format($out / self::DAYS, 1, ',', '.');

        return [
            'out' => $out, 'per_day_label' => "{$perDay} por dia",
            'days_left' => $days,
            'label' => $quantity === 0 ? 'Acabou.' : ($days === 0 ? 'Acaba hoje no ritmo atual.' : ($days === 1 ? 'Dura cerca de 1 dia.' : "Dura cerca de {$days} dias.")),
            'restock' => $low || $days <= self::RESTOCK_WITHIN,
        ];
    }

    /**
     * P2: por profissional, o que retirou e o que os serviços dele gastaram pelo kit atual.
     *
     * @return list<array{professional: string, withdrawn: int, expected_label: string, difference_label: string, over: bool}>
     */
    public static function byProfessional(Product $product, Unit $unit): array
    {
        $since = self::since();
        $withdrawn = DB::table('professional_consumptions')->where('product_id', $product->id)->where('unit_id', $unit->id)
            ->where('status', '!=', 'cancelled')->where('consumed_at', '>=', $since)
            ->groupBy('professional_id')->selectRaw('professional_id, sum(quantity) as total')->pluck('total', 'professional_id');
        // milésimos de unidade previstos: quantidade do item × uso no kit
        $expected = DB::table('tab_items as ti')->join('tabs as t', 't.id', '=', 'ti.tab_id')
            ->join('service_supplies as ss', fn ($j) => $j->on('ss.service_id', '=', 'ti.service_id')->where('ss.product_id', '=', $product->id))
            ->where('t.unit_id', $unit->id)->where('t.status', 'paid')->where('t.business_date', '>=', $since->setTimezone($unit->timezone)->toDateString())
            ->where('ti.kind', 'service')
            ->groupBy('ti.professional_id')
            ->selectRaw("ti.professional_id, sum(ti.quantity * (CASE WHEN ss.mode = 'quantity' THEN ss.quantity_milli ELSE 1000.0 / ss.yield_count END)) as total")
            ->pluck('total', 'professional_id');
        $ids = array_values(array_unique([...array_keys($withdrawn->all()), ...array_keys($expected->all())]));
        if ($ids === []) {
            return [];
        }
        $names = DB::table('professionals')->whereIn('id', $ids)->pluck('display_name', 'id');
        $fmt = fn (float $v) => number_format($v, 1, ',', '.');
        $rows = [];
        foreach ($ids as $id) {
            $w = (int) ($withdrawn[$id] ?? 0);
            $e = round((float) ($expected[$id] ?? 0) / 1000, 1);
            $diff = round($w - $e, 1);
            $rows[] = [
                'professional' => (string) ($names[$id] ?? '—'), 'withdrawn' => $w,
                'expected_label' => $fmt($e), 'difference_label' => ($diff > 0 ? '+' : '').$fmt($diff), 'over' => $diff > 0,
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['professional'], $b['professional']));

        return $rows;
    }
}
