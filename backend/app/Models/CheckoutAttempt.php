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
 * @property string|null $account_id
 * @property string|null $terminal_id
 * @property string $origin staff|customer
 * @property string|null $qr_data
 * @property string|null $external_payment_id
 * @property string|null $payer_email Pix: só até a ordem ser criada
 * @property Carbon|null $submitted_at
 * @property Carbon|null $checked_at
 * @property int $checks
 * @property Carbon $created_at
 * @property-read Tab $tab
 * @property-read PaymentMethod $method
 */
class CheckoutAttempt extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PENDING = 'pending';

    public const QUEUED = 'queued';

    public const UNKNOWN = 'unknown';

    /** Em andamento: prendem a comanda (índice único parcial). */
    public const OPEN = [self::QUEUED, self::PENDING, self::UNKNOWN];

    public const LABELS = [
        'queued' => 'Na fila da maquininha', 'unknown' => 'Sem resposta da operadora: consultando', 'pending' => 'Aguardando pagamento', 'approved' => 'Pago (confirmado pelo provedor)', 'rejected' => 'Recusado', 'cancelled' => 'Cancelado',
        'expired' => 'Expirado', 'exception' => 'Precisa de revisão',
    ];

    public const CHANNELS = ['point' => 'Maquininha', 'qr' => 'QR Code no balcão', 'pix' => 'Pix (copia e cola)'];

    /** Formas da unidade aceitas por canal. */
    public const CHANNEL_KINDS = ['point' => ['debit', 'credit', 'pix'], 'qr' => ['pix', 'debit', 'credit'], 'pix' => ['pix']];

    /** Tipo informado pela operadora → forma da unidade (a forma efetivamente usada pelo cliente). */
    public const PROVIDER_KINDS = ['credit_card' => 'credit', 'debit_card' => 'debit', 'bank_transfer' => 'pix'];

    protected $hidden = ['qr_data', 'payer_email'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'finished_at' => 'datetime', 'submitted_at' => 'datetime', 'checked_at' => 'datetime',
            'amount_cents' => 'integer', 'tab_version' => 'integer', 'checks' => 'integer', 'qr_data' => 'encrypted', 'payer_email' => 'encrypted'];
    }

    /** Tentativa em andamento (fila, pendente ou sem resposta) que prende a comanda. */
    public static function pendingFor(string $tabId): ?self
    {
        return self::query()->where('tab_id', $tabId)->whereIn('status', self::OPEN)->first();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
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
