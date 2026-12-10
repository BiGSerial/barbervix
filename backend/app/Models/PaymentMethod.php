<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Forma de pagamento da unidade (1.7). Só registro: nenhuma é integrada (ADR-0006).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $name
 * @property string $kind
 * @property bool $active
 * @property int $position
 * @property string|null $financial_account_id conta externa onde o valor cai (1.24b)
 */
class PaymentMethod extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['unit_id', 'name', 'kind', 'active', 'position'];

    protected $attributes = ['active' => true, 'position' => 0];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'position' => 'integer'];
    }
}
