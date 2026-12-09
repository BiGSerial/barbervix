<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Produto consumido pelo profissional, descontado no acerto (1.15).
 *
 * @property string $id
 * @property string $unit_id
 * @property string $professional_id
 * @property string $product_id
 * @property string $product_name
 * @property int $quantity
 * @property int $unit_price_cents
 * @property int $regular_price_cents
 * @property int|null $unit_cost_cents
 * @property int $total_cents
 * @property Carbon $consumed_at
 * @property Carbon $business_date
 * @property string $status
 * @property bool $charged false = material da barbearia (1.20b)
 * @property string|null $payout_id
 * @property string|null $created_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property-read Unit $unit
 * @property-read Professional $professional
 * @property-read User|null $author
 */
class ProfessionalConsumption extends Model
{
    use BelongsToOrganization, HasUuids;

    public const OPEN = 'open';

    public const SETTLED = 'settled';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['charged' => 'boolean',
            'quantity' => 'integer', 'unit_price_cents' => 'integer', 'regular_price_cents' => 'integer', 'unit_cost_cents' => 'integer', 'total_cents' => 'integer',
            'consumed_at' => 'datetime', 'business_date' => 'date', 'cancelled_at' => 'datetime',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::OPEN => 'Em aberto',
            self::SETTLED => 'Acertado',
            self::CANCELLED => 'Cancelado',
            default => $status,
        };
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
