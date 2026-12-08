<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Movimentação de estoque (E8): nunca editada nem apagada.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $product_id
 * @property string $kind
 * @property int $quantity
 * @property int $balance_after
 * @property int|null $unit_cost_cents
 * @property string|null $reason
 * @property string|null $tab_id
 * @property string|null $tab_item_id
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $author
 * @property-read Tab|null $tab
 */
class StockMovement extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ENTRY = 'entry';

    public const COUNT = 'count';

    public const LOSS = 'loss';

    public const SALE = 'sale';

    public const SALE_RETURN = 'sale_return';

    public const STAFF_USE = 'staff_use';

    public const STAFF_RETURN = 'staff_return';

    public $timestamps = false;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'balance_after' => 'integer', 'unit_cost_cents' => 'integer', 'created_at' => 'datetime'];
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::ENTRY => 'Entrada',
            self::COUNT => 'Contagem',
            self::LOSS => 'Perda/uso interno',
            self::SALE => 'Venda',
            self::SALE_RETURN => 'Devolução',
            self::STAFF_USE => 'Consumo da equipe',
            self::STAFF_RETURN => 'Consumo cancelado',
            default => $kind,
        };
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Tab, $this> */
    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }
}
