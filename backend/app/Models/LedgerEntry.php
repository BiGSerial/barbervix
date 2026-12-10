<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lançamento do registro financeiro (1.24b, ADR-0010). Somente inserção (gatilho no banco).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string|null $fiscal_entity_id
 * @property string $event_key
 * @property string $nature
 * @property string $chart_account_id
 * @property string|null $cost_center_id
 * @property string|null $counterparty_id
 * @property string|null $financial_account_id
 * @property int $result_cents
 * @property int $cash_cents
 * @property Carbon $occurred_on
 * @property Carbon|null $competence
 * @property Carbon|null $due_on
 * @property Carbon|null $settled_on
 * @property string $origin_type
 * @property string|null $origin_id
 * @property string|null $group_id
 * @property string $description
 * @property string|null $reversal_of
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Unit $unit
 * @property-read ChartAccount $chartAccount
 * @property-read FinancialAccount|null $financialAccount
 * @property-read Counterparty|null $counterparty
 * @property-read CostCenter|null $costCenter
 * @property-read User|null $author
 */
class LedgerEntry extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'result_cents' => 'integer', 'cash_cents' => 'integer', 'occurred_on' => 'date', 'competence' => 'date',
            'due_on' => 'date', 'settled_on' => 'date', 'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<ChartAccount, $this> */
    public function chartAccount(): BelongsTo
    {
        return $this->belongsTo(ChartAccount::class);
    }

    /** @return BelongsTo<FinancialAccount, $this> */
    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
