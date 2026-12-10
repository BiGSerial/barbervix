<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Loja e caixa (POS) da conta da operadora ligados a uma unidade.
 *
 * @property string $id
 * @property string $account_id
 * @property string $unit_id
 * @property string|null $external_store_id
 * @property string|null $store_id
 * @property string|null $external_pos_id
 * @property string|null $pos_id
 */
class PaymentUnitBinding extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];
}
