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
 * @property int $settle_days prazo de recebimento do cartão (1.24, F20)
 * @property int $fee_bp taxa em centésimos de ponto percentual (F20)
 * @property string|null $financial_account_id conta externa onde o valor cai (1.24b)
 */
class PaymentMethod extends Model
{
    use BelongsToOrganization, HasUuids;

    /** Cartão com prazo ou taxa vira a receber; fiado sempre (F21, F24). */
    public function defersCash(): bool
    {
        return $this->kind === 'account' || (in_array($this->kind, ['debit', 'credit'], true) && ($this->settle_days > 0 || $this->fee_bp > 0));
    }

    protected $fillable = ['unit_id', 'name', 'kind', 'active', 'position', 'settle_days', 'fee_bp'];

    protected $attributes = ['active' => true, 'position' => 0];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'position' => 'integer', 'settle_days' => 'integer', 'fee_bp' => 'integer'];
    }
}
