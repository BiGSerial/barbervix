<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Vale/adiantamento ou bônus de um acerto (1.14, R3).
 *
 * @property string $id
 * @property string $payout_id
 * @property string $kind advance|bonus
 * @property string $description
 * @property int $amount_cents
 */
class CommissionPayoutLine extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['payout_id', 'kind', 'description', 'amount_cents'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}
