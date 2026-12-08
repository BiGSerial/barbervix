<?php

namespace App\Actions\Products;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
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

    public function entry(Product $product, Unit $unit, int $quantity, ?int $unitCostCents, ?string $note): StockMovement
    {
        $this->authorize($unit);

        return DB::transaction(function () use ($product, $unit, $quantity, $unitCostCents, $note) {
            $move = StockLedger::move($product, $unit->id, StockMovement::ENTRY, $quantity, ['unit_cost_cents' => $unitCostCents, 'reason' => $note]);
            $this->audit->record('stock.entry', $product, null, array_filter([
                'quantity' => $quantity, 'balance' => $move->balance_after,
                'cost' => $unitCostCents === null ? null : Money::format($unitCostCents), 'note' => $note,
            ], fn ($v) => $v !== null), $unit->id);

            return $move;
        });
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
