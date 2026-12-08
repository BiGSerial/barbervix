<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saldo de um produto numa unidade (E5–E8). Só muda por StockLedger, com trava.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $product_id
 * @property string $unit_id
 * @property int $quantity
 * @property int $min_quantity
 * @property-read Product $product
 */
class ProductStock extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['quantity' => 0, 'min_quantity' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'min_quantity' => 'integer'];
    }

    /** "sem estoque", "estoque baixo" ou null (E7). */
    public static function level(int $quantity, int $min): ?string
    {
        return match (true) {
            $quantity <= 0 => 'out',
            $min > 0 && $quantity <= $min => 'low',
            default => null,
        };
    }

    public static function levelLabel(?string $level): ?string
    {
        return match ($level) {
            'out' => 'Sem estoque',
            'low' => 'Estoque baixo',
            default => null,
        };
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
