<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tentativa de cobrança externa (1.33a).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $tab_id
 * @property int $tab_version
 * @property string $provider
 * @property string $environment
 * @property string $channel
 * @property string $payment_method_id
 * @property int $amount_cents
 * @property string $status
 * @property string|null $external_id
 * @property string|null $provider_status
 * @property string $idempotency_key
 * @property string $settle_request_id
 * @property string|null $exception_reason
 * @property string|null $requested_by
 * @property Carbon $expires_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property-read Tab $tab
 * @property-read PaymentMethod $method
 */
class CheckoutAttempt extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PENDING = 'pending';

    public const LABELS = [
        'pending' => 'Aguardando pagamento', 'approved' => 'Pago (confirmado pelo provedor)', 'rejected' => 'Recusado', 'cancelled' => 'Cancelado',
        'expired' => 'Expirado', 'exception' => 'Precisa de revisão',
    ];

    public const CHANNELS = ['point' => 'Maquininha', 'pix' => 'Pix'];

    /** Formas da unidade aceitas por canal. */
    public const CHANNEL_KINDS = ['point' => ['debit', 'credit', 'pix'], 'pix' => ['pix']];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'finished_at' => 'datetime', 'amount_cents' => 'integer', 'tab_version' => 'integer'];
    }

    public static function pendingFor(string $tabId): ?self
    {
        return self::query()->where('tab_id', $tabId)->where('status', self::PENDING)->first();
    }

    /** @return BelongsTo<Tab, $this> */
    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }
}
