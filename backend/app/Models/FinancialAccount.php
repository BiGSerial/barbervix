<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Conta financeira (1.24b): representação de uma conta EXTERNA da barbearia (gaveta do caixa,
 * conta bancária, adquirente, provedor de pagamento). O BarberVix não oferece conta, carteira
 * nem guarda dinheiro: só registra o que a barbearia informa ou importa.
 *
 * @property string $id
 * @property string|null $unit_id
 * @property string|null $fiscal_entity_id
 * @property string $kind cash_drawer|bank|acquirer|payment_provider|other
 * @property string $name
 * @property string|null $institution
 * @property string|null $account_hint
 * @property int $opening_balance_cents
 * @property Carbon|null $opening_on
 * @property bool $active
 * @property-read Unit|null $unit
 */
class FinancialAccount extends Model
{
    use BelongsToOrganization, HasUuids;

    public const KINDS = [
        'cash_drawer' => 'Gaveta do caixa', 'bank' => 'Conta bancária', 'acquirer' => 'Adquirente (maquininha)',
        'payment_provider' => 'Provedor de pagamento', 'other' => 'Outra',
    ];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['opening_balance_cents' => 'integer', 'opening_on' => 'date', 'active' => 'boolean'];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
