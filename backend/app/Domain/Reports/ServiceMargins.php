<?php

namespace App\Domain\Reports;

use App\Domain\Tabs\TabTotals;
use App\Models\CommissionEntry;
use App\Models\Product;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Money;

/** Relatório "Margem dos serviços" (1.16, F15–F19). Tudo em centavos; percentuais com uma casa. */
final class ServiceMargins
{
    /** @return array<string, mixed> */
    public static function run(Unit $unit, string $from, string $to): array
    {
        $tabs = Tab::query()->with('items')->where('unit_id', $unit->id)->where('status', Tab::PAID)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->get();

        $itemIds = $tabs->flatMap(fn (Tab $t) => $t->items->pluck('id'))->all();
        /** @var array<string, int> $commission */
        $commission = CommissionEntry::query()->whereIn('tab_item_id', $itemIds)->where('status', '!=', CommissionEntry::CANCELLED)
            ->groupBy('tab_item_id')->selectRaw('tab_item_id, sum(amount_cents) as total')->pluck('total', 'tab_item_id')
            ->map(fn ($v) => (int) $v)->all();

        $services = $products = [];
        foreach ($tabs as $tab) {
            $final = TabTotals::of($tab)->finalByItem;
            foreach ($tab->items as $item) {
                $revenue = $final[$item->id] ?? 0;
                if ($item->isProduct()) {
                    $key = (string) $item->product_id;
                    $products[$key] ??= ['name' => $item->name, 'quantity' => 0, 'revenue' => 0];
                    $products[$key]['quantity'] += $item->quantity;
                    $products[$key]['revenue'] += $revenue;

                    continue;
                }
                $key = (string) $item->service_id;
                $services[$key] ??= ['name' => $item->name, 'quantity' => 0, 'revenue' => 0, 'material' => 0, 'commission' => 0, 'without_sheet' => 0];
                $services[$key]['quantity'] += $item->quantity;
                $services[$key]['revenue'] += $revenue;
                $services[$key]['commission'] += $commission[$item->id] ?? 0;
                if ($item->material_cost_cents === null) {
                    $services[$key]['without_sheet'] += $item->quantity; // F18
                } else {
                    $services[$key]['material'] += $item->material_cost_cents * $item->quantity; // F14
                }
            }
        }

        uasort($services, fn ($a, $b) => $b['revenue'] <=> $a['revenue'] ?: strcmp($a['name'], $b['name']));
        $rows = [];
        $sum = ['quantity' => 0, 'revenue' => 0, 'material' => 0, 'commission' => 0, 'without_sheet' => 0];
        foreach ($services as $id => $s) {
            foreach ($sum as $k => $_) {
                $sum[$k] += $s[$k];
            }
            $rows[] = ['service_id' => $id] + self::line($s);
        }

        $costs = Product::query()->whereIn('id', array_keys($products))->pluck('cost_cents', 'id')->all();
        $productRows = [];
        $productSum = ['quantity' => 0, 'revenue' => 0, 'cost' => 0];
        $productMissing = [];
        foreach ($products as $id => $p) {
            $unitCost = $costs[$id] ?? null;
            $cost = $unitCost === null ? null : (int) $unitCost * $p['quantity'];
            if ($cost === null) {
                $productMissing[] = $p['name'];
            }
            $productSum['quantity'] += $p['quantity'];
            $productSum['revenue'] += $p['revenue'];
            $productSum['cost'] += $cost ?? 0;
            $productRows[] = [
                'product_id' => $id, 'name' => $p['name'], 'quantity' => $p['quantity'],
                'revenue_cents' => $p['revenue'], 'revenue_label' => Money::format($p['revenue']),
                'cost_cents' => $cost, 'cost_label' => $cost === null ? 'Sem custo' : Money::format($cost),
                'margin_label' => $cost === null ? null : Money::format($p['revenue'] - $cost),
                'margin_percent_label' => $cost === null ? null : self::percent($p['revenue'] - $cost, $p['revenue']),
            ];
        }
        usort($productRows, fn ($a, $b) => $b['revenue_cents'] <=> $a['revenue_cents']);

        return [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'from' => $from, 'to' => $to,
            'tab_count' => $tabs->count(),
            'services' => $rows,
            'totals' => self::line(['name' => 'Total'] + $sum),
            'products' => $productRows,
            'product_totals' => [
                'quantity' => $productSum['quantity'], 'revenue_label' => Money::format($productSum['revenue']),
                'cost_label' => Money::format($productSum['cost']), 'margin_label' => Money::format($productSum['revenue'] - $productSum['cost']),
            ],
            'warnings' => array_values(array_filter([
                $sum['without_sheet'] > 0 ? "{$sum['without_sheet']} atendimento(s) sem ficha técnica: o custo do material deles não está no relatório." : null,
                $productMissing === [] ? null : 'Produto vendido sem custo cadastrado: '.implode(', ', $productMissing).'.',
            ])),
        ];
    }

    /**
     * @param  array{name: string, quantity: int, revenue: int, material: int, commission: int, without_sheet: int}  $s
     * @return array<string, mixed>
     */
    private static function line(array $s): array
    {
        $margin = $s['revenue'] - $s['material'] - $s['commission'];

        return [
            'name' => $s['name'], 'quantity' => $s['quantity'], 'without_sheet' => $s['without_sheet'],
            'revenue_cents' => $s['revenue'], 'revenue_label' => Money::format($s['revenue']),
            'material_cents' => $s['material'], 'material_label' => Money::format($s['material']),
            'commission_cents' => $s['commission'], 'commission_label' => Money::format($s['commission']),
            'margin_cents' => $margin, 'margin_label' => Money::format($margin),
            'margin_percent_label' => self::percent($margin, $s['revenue']),
        ];
    }

    private static function percent(int $part, int $whole): ?string
    {
        return $whole > 0 ? number_format($part * 100 / $whole, 1, ',', '.').'%' : null;
    }
}
