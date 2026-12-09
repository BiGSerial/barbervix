<?php

namespace App\Domain\Products;

use App\Models\Product;
use App\Models\ProductStock;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;

/** Busca de produtos por código ou nome, com o saldo da unidade (E16). */
final class ProductSearch
{
    public const LIMIT = 30;

    /**
     * @param  array{q?: string|null, code?: string|null, status?: string|null, low?: bool, for_sale?: bool, category?: string|null, restock?: bool}  $filters
     * @return array{items: list<array<string, mixed>>, exact: string|null}
     */
    public static function run(string $unitId, array $filters, bool $withCost = false): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $code = trim((string) ($filters['code'] ?? ''));
        $key = Barcode::lookupKey($code !== '' ? $code : $q);
        $exact = $key === null ? null : Product::query()->where('barcode_key', $key)->value('id');

        $query = Product::query()->with('category')
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'products.id')->where('ps.unit_id', '=', $unitId))
            ->select('products.*', 'ps.quantity as stock_quantity', 'ps.min_quantity as stock_min');
        if ($code !== '') {
            $query->whereRaw('false')->when($exact !== null, fn ($w) => $w->orWhere('products.id', $exact));
        } elseif ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w->where('products.name', 'ilike', $like)->when($exact !== null, fn ($o) => $o->orWhere('products.id', $exact)));
        }
        if (($filters['status'] ?? null) !== null && $filters['status'] !== 'all') {
            $query->where('products.status', $filters['status']);
        }
        if ($filters['for_sale'] ?? false) {
            $query->where('products.usage', '!=', Product::SUPPLY); // insumo não é vendido nem consumido (F6)
        }
        if (($filters['category'] ?? null) !== null) { // C3
            $filters['category'] === 'none' ? $query->whereNull('products.category_id') : $query->where('products.category_id', $filters['category']);
        }
        if ($filters['restock'] ?? false) { // P3: no mínimo, sem estoque ou dura até 7 dias no ritmo de 30 dias
            $query->whereRaw('(coalesce(ps.quantity, 0) <= 0 OR (ps.min_quantity > 0 AND ps.quantity <= ps.min_quantity)
                OR coalesce(ps.quantity, 0) * ? <= ? * coalesce((SELECT -sum(sm.quantity) FROM stock_movements sm WHERE sm.product_id = products.id
                AND sm.unit_id = ? AND sm.kind IN (\'sale\', \'sale_return\', \'staff_use\', \'staff_return\', \'loss\') AND sm.created_at >= ?), 0))',
                [RestockForecast::DAYS, RestockForecast::RESTOCK_WITHIN, $unitId, RestockForecast::since()]);
        }
        if ($filters['low'] ?? false) {
            $query->whereRaw('(coalesce(ps.quantity, 0) <= 0 OR (ps.min_quantity > 0 AND ps.quantity <= ps.min_quantity))');
        }
        $products = $query->orderByRaw('products.id = ? desc', [$exact ?? '00000000-0000-0000-0000-000000000000'])
            ->orderByRaw('products.name COLLATE "pt-BR-x-icu"')->limit(self::LIMIT)->get();

        return [
            'items' => array_values($products->map(fn (Product $p) => self::row($p, (int) $p->getAttribute('stock_quantity'), (int) $p->getAttribute('stock_min'), $withCost))->all()),
            'exact' => $exact,
        ];
    }

    /** @return array<string, mixed> */
    public static function row(Product $p, int $quantity, int $min, bool $withCost): array
    {
        $level = ProductStock::level($quantity, $min);
        $org = app(TenantContext::class)->organization();
        $staff = Pricing::staffPrice($p, $org);

        return [
            'id' => $p->id, 'name' => $p->name, 'barcode' => $p->barcode,
            'price_cents' => $p->price_cents, 'price_label' => $p->price_cents === null ? null : Money::format($p->price_cents),
            'usage' => $p->usage, 'usage_label' => Product::usageLabel($p->usage), 'for_sale' => $p->forSale(),
            // Preço para a equipe (1.15): o que o colaborador paga no consumo.
            // Preço para a equipe (1.15/1.20): valor fixo do produto ou regra da barbearia (R9).
            'staff_price_cents' => $p->staff_price_cents,
            'staff_price_label' => $staff['cents'] === null ? null : Money::format($staff['cents']),
            'staff_price_source' => $staff['label'],
            'has_staff_price' => $p->staff_price_cents !== null,
            'package_units' => $p->package_units, 'package_label' => $p->package_label,
            'category' => $p->category === null ? null : ['id' => $p->category->id, 'name' => $p->category->name],
            'staff_withdrawal' => $p->staff_withdrawal, 'staff_withdrawal_label' => Product::withdrawalLabel($p->staff_withdrawal),
            'status' => $p->status, 'status_label' => $p->status === Product::ACTIVE ? 'Ativo' : 'Inativo',
            'stock' => ['quantity' => $quantity, 'min' => $min, 'level' => $level, 'level_label' => ProductStock::levelLabel($level)],
        ] + ($withCost ? [
            'cost_cents' => $p->cost_cents, 'cost_label' => $p->cost_cents === null ? null : Money::format($p->cost_cents),
            'pricing' => $p->pricing, 'pricing_label' => $p->pricing === Product::MARKUP ? 'Pela margem' : 'Preço fixo',
            'markup_percent' => $p->markup_percent, 'effective_markup' => Pricing::markupOf($p, $org),
            'margin' => Pricing::margins($p->price_cents, $p->cost_cents),
            'staff_price_warning' => $staff['warning'],
        ] : []);
    }
}
