<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conta do plano de contas gerencial (1.24b).
 *
 * @property string $id
 * @property string|null $parent_id
 * @property string|null $key
 * @property string $code
 * @property string $name
 * @property string $nature revenue|deduction|cost|expense|non_result
 * @property string|null $dre_group
 * @property bool $system
 * @property bool $active
 * @property-read ChartAccount|null $parent
 */
class ChartAccount extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['system' => 'boolean', 'active' => 'boolean'];
    }

    /** @return BelongsTo<ChartAccount, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
