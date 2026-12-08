<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Autorização offline emitida com internet para um aparelho (1.9, O2–O4).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $device_id
 * @property Carbon $issued_at
 * @property Carbon $expires_at
 * @property int $skew_ms
 * @property int $max_payment_cents
 * @property array<string, list<string>> $operators membership_id => operações liberadas
 * @property string $price_version
 * @property string|null $issued_by
 */
class OfflineGrant extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'expires_at' => 'datetime', 'skew_ms' => 'integer', 'max_payment_cents' => 'integer', 'operators' => 'array'];
    }
}
