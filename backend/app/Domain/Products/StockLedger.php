<?php

namespace App\Domain\Products;

use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Único caminho que muda o saldo (E5, E8): trava o saldo do produto na unidade, confere que não fica
 * negativo, grava o novo saldo e a movimentação. Sempre dentro da transação de quem chama.
 */
final class StockLedger
{
    public const MAX_BALANCE = 99999;

    /** Saldo travado (cria a linha zerada se ainda não existir). */
    public static function lock(Product $product, string $unitId): ProductStock
    {
        DB::table('product_stocks')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'organization_id' => $product->organization_id, 'product_id' => $product->id,
            'unit_id' => $unitId, 'quantity' => 0, 'min_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        /** @var ProductStock */
        return ProductStock::query()->where('product_id', $product->id)->where('unit_id', $unitId)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array{reason?: string|null, unit_cost_cents?: int|null, tab_id?: string|null, tab_item_id?: string|null}  $extra
     */
    public static function move(Product $product, string $unitId, string $kind, int $delta, array $extra = []): StockMovement
    {
        $stock = self::lock($product, $unitId);
        $after = $stock->quantity + $delta;
        if ($after < 0) {
            throw new BusinessRuleException('insufficient_stock',
                $stock->quantity === 0 ? "Sem estoque de {$product->name} nesta unidade." : "Só há {$stock->quantity} de {$product->name} em estoque nesta unidade.",
                409, ['quantity' => ['Estoque insuficiente.']], ['available' => $stock->quantity]);
        }
        if ($after > self::MAX_BALANCE) {
            throw new BusinessRuleException('stock_limit', 'O saldo não pode passar de '.number_format(self::MAX_BALANCE, 0, ',', '.').' unidades.', 422, ['quantity' => ['Quantidade alta demais.']]);
        }
        $stock->forceFill(['quantity' => $after])->save();

        return StockMovement::create([
            'unit_id' => $unitId, 'product_id' => $product->id, 'kind' => $kind, 'quantity' => $delta, 'balance_after' => $after,
            'unit_cost_cents' => $extra['unit_cost_cents'] ?? null, 'reason' => $extra['reason'] ?? null,
            'tab_id' => $extra['tab_id'] ?? null, 'tab_item_id' => $extra['tab_item_id'] ?? null,
            'created_by' => auth()->id(), 'created_at' => now(),
        ]);
    }
}
