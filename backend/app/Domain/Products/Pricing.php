<?php

namespace App\Domain\Products;

use App\Models\Organization;
use App\Models\Product;
use App\Support\Money;

/**
 * Cálculos de preço da 1.20 (R2, R6, R9). Só inteiros em centavos; arredondamento sempre para cima,
 * para o preço nunca ficar abaixo da margem pedida.
 */
final class Pricing
{
    public const ROUNDINGS = ['cents' => 1, 'ten_cents' => 10, 'fifty_cents' => 50, 'real' => 100];

    public const ROUNDING_LABELS = ['cents' => 'Centavo', 'ten_cents' => 'R$ 0,10', 'fifty_cents' => 'R$ 0,50', 'real' => 'R$ 1,00'];

    public const STAFF_RULES = ['sale' => 'Preço de venda', 'cost' => 'Preço de custo (margem zero)', 'cost_plus' => 'Custo + margem mínima'];

    public const MAX_PRICE = 1_000_000;

    public const DEFAULTS = ['default_markup_percent' => 100, 'rounding' => 'ten_cents', 'staff_rule' => 'sale', 'staff_markup_percent' => 10];

    /** @return array{default_markup_percent: int, rounding: string, staff_rule: string, staff_markup_percent: int} */
    public static function policy(Organization $org): array
    {
        $raw = $org->pricing ?? [];
        /** @var array{default_markup_percent: int, rounding: string, staff_rule: string, staff_markup_percent: int} */
        $p = array_intersect_key($raw, self::DEFAULTS) + self::DEFAULTS;

        return $p;
    }

    /** R2: custo de uma unidade a partir da embalagem (meio centavo para cima). */
    public static function unitCost(int $packageCostCents, int $units): int
    {
        return intdiv(2 * $packageCostCents + $units, 2 * $units);
    }

    /** R6: custo × (1 + margem), para cima no degrau. Null se passar do limite. */
    public static function fromCost(int $costCents, int $markupPercent, string $rounding): ?int
    {
        $step = self::ROUNDINGS[$rounding] ?? 1;
        $exact = intdiv($costCents * (100 + $markupPercent) + 99, 100); // centavo para cima
        $price = intdiv($exact + $step - 1, $step) * $step;
        if ($price < 1) {
            $price = $step;
        }

        return $price > self::MAX_PRICE ? null : $price;
    }

    /** Reajuste percentual sobre o preço (R11), com o mesmo arredondamento. */
    public static function adjust(int $priceCents, int $percent, string $rounding): ?int
    {
        $step = self::ROUNDINGS[$rounding] ?? 1;
        $exact = intdiv($priceCents * (100 + $percent) + 99, 100);
        $price = max($step, intdiv($exact + $step - 1, $step) * $step);

        return $price > self::MAX_PRICE ? null : $price;
    }

    /** Margem do produto: a dele ou a padrão. */
    public static function markupOf(Product $p, Organization $org): int
    {
        return $p->markup_percent ?? self::policy($org)['default_markup_percent'];
    }

    /** Preço calculado do produto pela margem (null se não der: sem custo ou fora do limite). */
    public static function priceFor(Product $p, Organization $org, ?int $markup = null, ?string $rounding = null): ?int
    {
        if ($p->cost_cents === null) {
            return null;
        }

        return self::fromCost($p->cost_cents, $markup ?? self::markupOf($p, $org), $rounding ?? self::policy($org)['rounding']);
    }

    /**
     * R9: preço do consumo da equipe e de onde ele veio.
     *
     * @return array{cents: int|null, source: string, label: string, warning: string|null}
     */
    public static function staffPrice(Product $p, Organization $org): array
    {
        $sale = $p->price_cents;
        if ($p->staff_price_cents !== null) {
            return ['cents' => $p->staff_price_cents, 'source' => 'fixed', 'label' => 'Valor fixo do produto', 'warning' => null];
        }
        $policy = self::policy($org);
        if ($sale === null) { // insumo cobrado (1.20b, R2): sobre o custo
            if ($p->cost_cents === null) {
                return ['cents' => null, 'source' => 'cost', 'label' => 'Sem custo', 'warning' => 'Insumo sem custo cadastrado não pode ser cobrado.'];
            }
            $price = $policy['staff_rule'] === 'cost_plus'
                ? (self::fromCost($p->cost_cents, $policy['staff_markup_percent'], $policy['rounding']) ?? $p->cost_cents) : $p->cost_cents;

            return ['cents' => $price, 'source' => 'cost', 'label' => $policy['staff_rule'] === 'cost_plus' ? "Custo + {$policy['staff_markup_percent']}%" : 'Pelo custo', 'warning' => null];
        }
        if ($policy['staff_rule'] === 'sale') {
            return ['cents' => $sale, 'source' => 'sale', 'label' => 'Igual ao de venda', 'warning' => null];
        }
        if ($p->cost_cents === null) {
            return ['cents' => $sale, 'source' => 'sale', 'label' => 'Igual ao de venda', 'warning' => 'Sem custo cadastrado: a equipe paga o preço de venda.'];
        }
        $price = $policy['staff_rule'] === 'cost'
            ? $p->cost_cents
            : (self::fromCost($p->cost_cents, $policy['staff_markup_percent'], $policy['rounding']) ?? $sale);
        $label = $policy['staff_rule'] === 'cost' ? 'Pelo custo' : "Custo + {$policy['staff_markup_percent']}%";

        return ['cents' => min($price, $sale), 'source' => $policy['staff_rule'], 'label' => $label, 'warning' => null];
    }

    /**
     * Margem de um preço sobre o custo (markup) e sobre o preço, uma casa decimal.
     *
     * @return array{markup_label: string|null, margin_label: string|null, profit_label: string|null}
     */
    public static function margins(?int $priceCents, ?int $costCents): array
    {
        if ($priceCents === null || $costCents === null) {
            return ['markup_label' => null, 'margin_label' => null, 'profit_label' => null];
        }
        $profit = $priceCents - $costCents;

        return [
            'markup_label' => $costCents === 0 ? null : self::percent($profit * 1000, $costCents).' sobre o custo',
            'margin_label' => $priceCents === 0 ? null : self::percent($profit * 1000, $priceCents).' do preço',
            'profit_label' => Money::format($profit),
        ];
    }

    private static function percent(int $numerator, int $denominator): string
    {
        $tenths = (int) round($numerator / $denominator);

        return number_format($tenths / 10, 1, ',', '.').'%';
    }
}
