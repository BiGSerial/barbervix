<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Forma informada pelo caixa numa comanda (1.7, ADR-0006). Estorno = linha negativa; nada é apagado.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $cash_session_id
 * @property string $tab_id
 * @property string $payment_method_id
 * @property string $method_name
 * @property string $method_kind
 * @property string $kind
 * @property int $amount_cents
 * @property int|null $received_cents
 * @property int $change_cents
 * @property string|null $reference
 * @property string|null $reversal_of
 * @property string $request_id
 * @property string|null $reason
 * @property Carbon|null $due_on vencimento do fiado (1.24)
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $author
 * @property-read Tab $tab
 */
class Payment extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'received_cents' => 'integer', 'change_cents' => 'integer', 'created_at' => 'datetime', 'due_on' => 'date'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Tab, $this> */
    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }
}
