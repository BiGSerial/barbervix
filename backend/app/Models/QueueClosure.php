<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Fila encerrada no dia (1.18): da unidade (professional_id nulo) ou de um barbeiro.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string|null $professional_id
 * @property Carbon $business_date
 * @property Carbon $closed_at
 * @property string|null $closed_by
 * @property Carbon|null $reopened_at
 * @property string|null $reopened_by
 * @property-read User|null $closer
 */
class QueueClosure extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['unit_id', 'professional_id', 'business_date', 'closed_at', 'closed_by'];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
