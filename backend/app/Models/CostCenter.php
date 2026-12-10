<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Centro de custo (1.24b): agrupa lançamentos além da unidade (ex.: "Loja", "Eventos").
 *
 * @property string $id
 * @property string|null $unit_id
 * @property string $code
 * @property string $name
 * @property bool $active
 * @property-read Unit|null $unit
 */
class CostCenter extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
