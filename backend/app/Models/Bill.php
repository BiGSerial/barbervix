<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Conta a pagar (financeiro 1.23, F12–F17).
 *
 * @property string $id
 * @property string $unit_id
 * @property string $category
 * @property string $description
 * @property int $amount_cents
 * @property Carbon $competence
 * @property Carbon $due_on
 * @property string|null $note
 * @property string $status
 * @property string|null $recurring_id
 * @property string|null $membership_id
 * @property Carbon|null $paid_on
 * @property int|null $paid_cents
 * @property int $deductions_cents
 * @property string|null $paid_method
 * @property string|null $paid_note
 * @property string|null $cash_movement_id
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 * @property string|null $chart_account_id subconta do plano (1.24b)
 * @property string|null $cost_center_id
 * @property string|null $counterparty_id fornecedor/credor (1.24b)
 * @property string|null $financial_account_id conta de onde saiu o pagamento (1.24b)
 * @property-read Unit $unit
 * @property-read Membership|null $membership
 * @property-read User|null $payer
 */
class Bill extends Model
{
    use BelongsToOrganization, HasUuids;

    public const OPEN = 'open';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const METHODS = [
        'cash_drawer' => 'Dinheiro do caixa', 'pix' => 'Pix', 'boleto' => 'Boleto', 'transfer' => 'Transferência',
        'auto_debit' => 'Débito automático', 'company_card' => 'Cartão da empresa',
    ];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer', 'paid_cents' => 'integer', 'deductions_cents' => 'integer',
            'competence' => 'date', 'due_on' => 'date', 'paid_on' => 'date', 'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /** @return HasMany<ProfessionalAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(ProfessionalAdjustment::class);
    }

    /** @return HasMany<ProfessionalConsumption, $this> */
    public function consumptions(): HasMany
    {
        return $this->hasMany(ProfessionalConsumption::class);
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }
}
