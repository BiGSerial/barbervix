<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Vale/adiantamento ou bônus registrado na conta do profissional (1.15, K17–K21).
 *
 * @property string $id
 * @property string $unit_id
 * @property string $professional_id
 * @property string $kind advance|bonus
 * @property int $amount_cents
 * @property string|null $method
 * @property string $description
 * @property Carbon $occurred_on
 * @property string $status
 * @property string|null $payout_id
 * @property string|null $created_by
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 * @property-read Professional $professional
 * @property-read Unit $unit
 * @property-read User|null $author
 */
class ProfessionalAdjustment extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ADVANCE = 'advance';

    public const BONUS = 'bonus';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'occurred_on' => 'date', 'cancelled_at' => 'datetime'];
    }

    public function kindLabel(): string
    {
        return $this->kind === self::BONUS ? 'Bônus' : 'Vale/adiantamento';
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
