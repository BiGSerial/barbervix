<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Comanda do atendimento (entrega 1.6).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $visit_id
 * @property string|null $appointment_id
 * @property string|null $client_id
 * @property string|null $walk_in_name
 * @property string|null $professional_id
 * @property Carbon $business_date
 * @property int $number
 * @property string $status
 * @property int $discount_cents
 * @property string|null $discount_reason
 * @property int $surcharge_cents
 * @property string|null $surcharge_reason
 * @property int $version
 * @property Carbon|null $closed_at
 * @property string|null $closed_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property string|null $created_by
 * @property Carbon|null $paid_at
 * @property string|null $paid_by
 * @property int|null $paid_total_cents
 * @property string|null $paid_request_id
 * @property Carbon $created_at
 * @property-read Unit $unit
 * @property-read Visit $visit
 * @property-read Client|null $client
 * @property-read Professional|null $professional
 * @property-read Collection<int, TabItem> $items
 * @property string|null $payer_counterparty_id pagador (1.24a)
 * @property string|null $tax_taker_counterparty_id tomador fiscal (1.24a)
 * @property-read Counterparty|null $payer
 * @property-read Counterparty|null $taxTaker
 */
class Tab extends Model
{
    use BelongsToOrganization, HasUuids;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const MAX_ITEMS = 30;

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['status' => self::OPEN, 'discount_cents' => 0, 'surcharge_cents' => 0, 'version' => 1];

    protected function casts(): array
    {
        return [
            'business_date' => 'date', 'number' => 'integer', 'discount_cents' => 'integer', 'surcharge_cents' => 'integer',
            'version' => 'integer', 'closed_at' => 'datetime', 'cancelled_at' => 'datetime', 'paid_at' => 'datetime', 'paid_total_cents' => 'integer',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return [self::OPEN => 'Aberta', self::CLOSED => 'Aguardando pagamento', self::PAID => 'Paga', self::CANCELLED => 'Cancelada'][$status] ?? $status;
    }

    public function personName(): string
    {
        return $this->client->name ?? $this->walk_in_name ?? 'Cliente';
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('created_at');
    }

    /** @return HasMany<TabItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(TabItem::class)->orderBy('position')->orderBy('created_at');
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'payer_counterparty_id');
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function taxTaker(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'tax_taker_counterparty_id');
    }
}
