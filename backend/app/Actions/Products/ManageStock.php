<?php

namespace App\Actions\Products;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Products\Pricing;
use App\Domain\Products\StockLedger;
use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Entrada, contagem, perda e estoque mínimo (E5–E8). Venda e devolução ficam em ManageTab. */
final class ManageStock
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /**
     * Entrada em unidades ou em embalagens (R1–R4). Com custo, atualiza o custo do produto e, se ele é
     * "pela margem", o preço (R3, R7).
     *
     * @param  array{count: int, units: int, cost_cents: int|null, label?: string|null, remember?: bool}|null  $package
     */
    public function entry(Product $product, Unit $unit, int $quantity, ?int $unitCostCents, ?string $note, ?array $package = null): StockMovement
    {
        $this->authorize($unit);
        if ($package !== null) {
            $quantity = $package['count'] * $package['units'];
            $unitCostCents = $package['cost_cents'] === null ? null : Pricing::unitCost($package['cost_cents'], $package['units']);
        }
        if ($quantity > StockLedger::MAX_BALANCE) {
            throw new BusinessRuleException('stock_limit', 'Uma entrada não pode passar de '.number_format(StockLedger::MAX_BALANCE, 0, ',', '.').' unidades.', 422, ['package_count' => ['Quantidade alta demais.']]);
        }

        return DB::transaction(function () use ($product, $unit, $quantity, $unitCostCents, $note, $package) {
            $move = StockLedger::move($product, $unit->id, StockMovement::ENTRY, $quantity, ['unit_cost_cents' => $unitCostCents, 'reason' => $note]);
            if ($package !== null) {
                $move->forceFill([
                    'package_count' => $package['count'], 'package_units' => $package['units'], 'package_cost_cents' => $package['cost_cents'],
                    'cost_mode' => ($package['remember'] ?? true) ? 'package' : 'total',
                ])->save();
            }
            $this->audit->record('stock.entry', $product, null, array_filter([
                'quantity' => $quantity, 'balance' => $move->balance_after,
                'package' => $package === null ? null : (($package['remember'] ?? true)
                    ? "{$package['count']} × {$package['units']}".($package['cost_cents'] === null ? '' : ' a '.Money::format($package['cost_cents']))
                    : "{$package['units']} un. por ".Money::format((int) $package['cost_cents'])),
                'cost' => $unitCostCents === null ? null : Money::format($unitCostCents), 'note' => $note,
            ], fn ($v) => $v !== null), $unit->id);
            $this->updateProduct($product, $unitCostCents, $package, $unit->id);

            return $move;
        });
    }

    /**
     * @param  array{count: int, units: int, cost_cents: int|null, label?: string|null, remember?: bool}|null  $package
     */
    private function updateProduct(Product $product, ?int $unitCost, ?array $package, string $unitId): void
    {
        /** @var Product $p */
        $p = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        if ($package !== null && ($package['remember'] ?? true) && ($p->package_units !== $package['units'] || (($package['label'] ?? null) !== null && $p->package_label !== $package['label']))) {
            $p->package_units = $package['units']; // R4: a última embalagem vira a sugestão
            $p->package_label = $package['label'] ?? $p->package_label;
        }
        if ($unitCost !== null && $unitCost !== $p->cost_cents) {
            $old = $p->cost_cents;
            $p->cost_cents = $unitCost;
            $this->audit->record('product.cost_updated', $p, ['cost' => $old === null ? null : Money::format($old)], array_filter([
                'cost' => Money::format($unitCost),
                'variation' => $old ? self::variation($old, $unitCost) : null,
            ]), $unitId);
            if ($p->pricing === Product::MARKUP && $p->forSale()) {
                $price = Pricing::priceFor($p, $this->context->organization());
                if ($price !== null && $price !== $p->price_cents) {
                    $this->audit->record('product.price_recalculated', $p, ['price' => $p->price_cents === null ? null : Money::format($p->price_cents)], [
                        'price' => Money::format($price), 'cost' => Money::format($unitCost), 'markup' => Pricing::markupOf($p, $this->context->organization()).'%',
                    ], $unitId);
                    $p->price_cents = $price;
                }
            }
        }
        if ($p->isDirty()) {
            $p->save();
        }
    }

    /** Variação percentual com uma casa ("+12,5%"). */
    public static function variation(int $old, int $new): string
    {
        $tenths = (int) round(($new - $old) * 1000 / $old);

        return ($tenths > 0 ? '+' : '').number_format($tenths / 10, 1, ',', '.').'%';
    }

    public function count(Product $product, Unit $unit, int $counted, string $reason): StockMovement
    {
        $this->authorize($unit);

        return DB::transaction(function () use ($product, $unit, $counted, $reason) {
            $current = StockLedger::lock($product, $unit->id)->quantity;
            if ($counted === $current) {
                throw new BusinessRuleException('no_change', "O saldo já é {$current}: nada a ajustar.", 409, ['quantity' => ['Igual ao saldo atual.']]);
            }
            $move = StockLedger::move($product, $unit->id, StockMovement::COUNT, $counted - $current, ['reason' => $reason]);
            $this->audit->record('stock.count', $product, ['balance' => $current], ['balance' => $counted, 'reason' => $reason], $unit->id);

            return $move;
        });
    }

    public function loss(Product $product, Unit $unit, int $quantity, string $reason): StockMovement
    {
        $this->authorize($unit);

        return DB::transaction(function () use ($product, $unit, $quantity, $reason) {
            $move = StockLedger::move($product, $unit->id, StockMovement::LOSS, -$quantity, ['reason' => $reason]);
            $this->audit->record('stock.loss', $product, null, ['quantity' => $quantity, 'balance' => $move->balance_after, 'reason' => $reason], $unit->id);

            return $move;
        });
    }

    public function setMinimum(Product $product, Unit $unit, int $minimum): ProductStock
    {
        $this->authorize($unit);

        return DB::transaction(function () use ($product, $unit, $minimum) {
            $stock = StockLedger::lock($product, $unit->id);
            if ($stock->min_quantity !== $minimum) {
                $this->audit->record('stock.min_updated', $product, ['minimum' => $stock->min_quantity], ['minimum' => $minimum], $unit->id);
                $stock->forceFill(['min_quantity' => $minimum])->save();
            }

            return $stock;
        });
    }

    private function authorize(Unit $unit): void
    {
        if (! $this->context->can(Permission::StockManage) || ! $this->context->canAccessUnit($unit)) {
            throw new BusinessRuleException('forbidden', 'Movimentar o estoque exige permissão da gerência.', 403);
        }
    }
}
