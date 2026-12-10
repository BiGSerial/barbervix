<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Conta a receber (1.24): cartão a cair, fiado ou entrada avulsa.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $source card|account|manual
 * @property string|null $category
 * @property string $status pending|received|cancelled
 * @property string $description
 * @property int $gross_cents
 * @property int $fee_cents
 * @property int $net_cents
 * @property int $fee_bp
 * @property Carbon $competence
 * @property Carbon $expected_on
 * @property string|null $payment_id
 * @property string|null $tab_id
 * @property string|null $client_id
 * @property string|null $counterparty_id
 * @property string|null $payment_method_id
 * @property string|null $financial_account_id
 * @property string|null $recurring_id
 * @property string|null $group_id
 * @property int|null $installment
 * @property int|null $installments
 * @property string|null $parent_id
 * @property string|null $reversal_of
 * @property Carbon|null $received_on
 * @property int|null $received_cents
 * @property string|null $received_payment_id
 * @property string|null $received_by
 * @property string|null $note
 * @property string|null $cancel_reason
 * @property string|null $created_by
 * @property-read Unit $unit
 * @property-read Client|null $client
 */
class Receivable extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PENDING = 'pending';

    public const RECEIVED = 'received';

    public const CANCELLED = 'cancelled';

    public const SOURCES = ['card' => 'Cartão a cair', 'account' => 'Fiado', 'manual' => 'Entrada avulsa'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'gross_cents' => 'integer', 'fee_cents' => 'integer', 'net_cents' => 'integer', 'fee_bp' => 'integer', 'received_cents' => 'integer',
            'installment' => 'integer', 'installments' => 'integer', 'competence' => 'date', 'expected_on' => 'date', 'received_on' => 'date',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }
}
