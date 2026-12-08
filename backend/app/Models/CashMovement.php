<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Reforço ou sangria. Acessado só pelo caixa (já filtrado pela organização).
 *
 * @property string $id
 * @property string $cash_session_id
 * @property string $kind
 * @property int $amount_cents
 * @property string $reason
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $author
 */
class CashMovement extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
