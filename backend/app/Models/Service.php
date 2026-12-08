<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $description
 * @property int $duration_min
 * @property int $buffer_min
 * @property int $price_cents
 * @property string $status
 */
class Service extends Model
{
    use BelongsToOrganization, HasUuids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const EDITABLE = ['name', 'description', 'duration_min', 'buffer_min', 'price_cents', 'status'];

    protected $fillable = self::EDITABLE;

    protected $attributes = ['buffer_min' => 0, 'status' => self::STATUS_ACTIVE];

    protected function casts(): array
    {
        return ['duration_min' => 'integer', 'buffer_min' => 'integer', 'price_cents' => 'integer'];
    }

    /** @return BelongsToMany<Unit, $this> */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class)->withPivot('price_cents');
    }

    /** @return BelongsToMany<Professional, $this> */
    public function professionals(): BelongsToMany
    {
        return $this->belongsToMany(Professional::class)->withPivot('duration_min');
    }

    /**
     * Ficha técnica (1.16).
     *
     * @return HasMany<ServiceSupply, $this>
     */
    public function supplies(): HasMany
    {
        return $this->hasMany(ServiceSupply::class)->orderBy('position');
    }
}
