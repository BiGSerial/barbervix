<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Gasto fixo (out) ou entrada recorrente (in): gera um lançamento por mês (financeiro F10, F11).
 *
 * @property string $id
 * @property string $unit_id
 * @property string $direction
 * @property string $category
 * @property string $description
 * @property int $amount_cents
 * @property int $due_day
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $membership_id
 * @property bool $active
 * @property-read Unit $unit
 * @property-read Membership|null $membership
 */
class RecurringEntry extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'due_day' => 'integer', 'starts_on' => 'date', 'ends_on' => 'date', 'active' => 'boolean'];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
