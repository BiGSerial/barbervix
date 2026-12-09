<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Horário extra de um profissional numa unidade, num dia (1.19, H8–H11).
 *
 * @property string $id
 * @property string $professional_id
 * @property string $unit_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $created_by
 * @property-read Unit $unit
 * @property-read Professional $professional
 */
class ExtraHour extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['professional_id', 'unit_id', 'starts_at', 'ends_at', 'created_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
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
}
