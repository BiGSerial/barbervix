<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Último NSU recebido do ADN por empresa e ambiente.
 *
 * @property string $id
 * @property string $fiscal_entity_id
 * @property string $environment
 * @property int $last_nsu
 * @property Carbon|null $synced_at
 * @property string|null $last_error_code
 */
class NfseDistributionCursor extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['last_nsu' => 'integer', 'synced_at' => 'datetime'];
    }
}
