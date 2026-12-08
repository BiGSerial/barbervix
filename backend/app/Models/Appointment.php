<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Agendamento. A situação (agendado/cancelado) é independente da presença (1.4).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $professional_id
 * @property string $client_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property Carbon $blocked_until
 * @property string $status
 * @property int $estimated_total_cents
 * @property string|null $note
 * @property string|null $cancel_reason
 * @property string|null $cancel_note
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $created_by
 * @property-read Unit $unit
 * @property-read Professional $professional
 * @property-read Client $client
 * @property-read Collection<int, AppointmentService> $items
 * @property-read Visit|null $visit
 */
class Appointment extends Model
{
    use BelongsToOrganization, HasUuids;

    public const SCHEDULED = 'scheduled';

    public const CANCELLED = 'cancelled';

    public const NO_SHOW = 'no_show';

    public const COMPLETED = 'completed';

    public const CANCEL_REASONS = [
        'client_request' => 'Cliente pediu',
        'shop' => 'Barbearia',
        'other' => 'Outro motivo',
    ];

    protected $fillable = [
        'id', 'unit_id', 'professional_id', 'client_id', 'starts_at', 'ends_at', 'blocked_until',
        'status', 'estimated_total_cents', 'note', 'created_by',
    ];

    protected $attributes = ['status' => self::SCHEDULED];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime', 'ends_at' => 'datetime', 'blocked_until' => 'datetime',
            'cancelled_at' => 'datetime', 'estimated_total_cents' => 'integer',
        ];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::SCHEDULED => 'Agendado',
            self::CANCELLED => 'Cancelado',
            self::NO_SHOW => 'Não compareceu',
            self::COMPLETED => 'Atendido',
            default => $status,
        };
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

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasOne<Visit, $this> */
    public function visit(): HasOne
    {
        return $this->hasOne(Visit::class);
    }

    /** @return HasMany<AppointmentService, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(AppointmentService::class)->orderBy('position');
    }
}
