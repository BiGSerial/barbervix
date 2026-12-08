<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Caixa de uma unidade, da abertura ao fechamento (1.7).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $status
 * @property int $opening_cents
 * @property string|null $opened_by
 * @property Carbon $opened_at
 * @property string|null $closed_by
 * @property Carbon|null $closed_at
 * @property string|null $close_request_id
 * @property-read Unit $unit
 * @property-read User|null $opener
 * @property-read User|null $closer
 * @property-read Collection<int, CashMovement> $movements
 * @property-read Collection<int, Payment> $payments
 * @property-read Collection<int, CashSessionCount> $counts
 */
class CashSession extends Model
{
    use BelongsToOrganization, HasUuids;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['opening_cents' => 'integer', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<User, $this> */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return HasMany<CashMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class)->orderBy('created_at');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('created_at');
    }

    /** @return HasMany<CashSessionCount, $this> */
    public function counts(): HasMany
    {
        return $this->hasMany(CashSessionCount::class);
    }
}
