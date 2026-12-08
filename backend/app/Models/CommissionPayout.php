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
 * Acerto de comissão e o recibo (1.14).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $professional_id
 * @property int $number
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property int $commission_cents
 * @property int $bonus_cents
 * @property int $advance_cents
 * @property int $net_cents
 * @property int $consumption_cents
 * @property string $method
 * @property Carbon $paid_on
 * @property string|null $note
 * @property string $status
 * @property array<string, mixed> $document
 * @property string $document_hash
 * @property string $issued_by
 * @property Carbon $issued_at
 * @property Carbon|null $signed_at
 * @property string|null $signed_by
 * @property string|null $signer_name
 * @property string|null $signer_ip
 * @property string|null $signer_user_agent
 * @property string|null $signature_image base64 do PNG
 * @property string|null $signature_image_hash
 * @property string|null $evidence_hash
 * @property Carbon|null $disputed_at
 * @property string|null $dispute_reason
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property-read Unit $unit
 * @property-read Professional $professional
 * @property-read Collection<int, CommissionPayoutLine> $lines
 */
class CommissionPayout extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PENDING = 'pending_signature';

    public const SIGNED = 'signed';

    public const DISPUTED = 'disputed';

    public const CANCELLED = 'cancelled';

    public const METHODS = ['cash' => 'Dinheiro', 'pix' => 'Pix', 'transfer' => 'Transferência', 'other' => 'Outra'];

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['signature_image', 'signer_ip', 'signer_user_agent'];

    protected function casts(): array
    {
        return [
            'period_from' => 'date', 'period_to' => 'date', 'paid_on' => 'date', 'document' => 'array',
            'issued_at' => 'datetime', 'signed_at' => 'datetime', 'disputed_at' => 'datetime', 'cancelled_at' => 'datetime',
            'number' => 'integer', 'commission_cents' => 'integer', 'bonus_cents' => 'integer', 'advance_cents' => 'integer', 'net_cents' => 'integer', 'consumption_cents' => 'integer',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::PENDING => 'Aguardando assinatura',
            self::SIGNED => 'Assinado',
            self::DISPUTED => 'Contestado',
            self::CANCELLED => 'Cancelado',
            default => $status,
        };
    }

    public function code(): string
    {
        return 'R-'.str_pad((string) $this->number, 6, '0', STR_PAD_LEFT);
    }

    public function verificationCode(): ?string
    {
        return $this->evidence_hash === null ? null : strtoupper(implode('-', str_split(substr($this->evidence_hash, 0, 16), 4)));
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /** @return HasMany<CommissionPayoutLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CommissionPayoutLine::class, 'payout_id');
    }
}
