<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pedido de folga ou férias do próprio barbeiro (1.19, H12–H16).
 *
 * @property string $id
 * @property string $professional_id
 * @property string $kind
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property string|null $note
 * @property string $status
 * @property string|null $requested_by
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property string|null $time_block_id
 * @property Carbon $created_at
 * @property-read Professional $professional
 * @property-read User|null $decider
 */
class TimeOffRequest extends Model
{
    use BelongsToOrganization, HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const KINDS = ['day_off', 'vacation'];

    protected $fillable = ['professional_id', 'kind', 'start_date', 'end_date', 'note', 'requested_by'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        // Observação cifrada (pode trazer motivo de saúde; seção 5 da 1.19).
        return ['start_date' => 'date', 'end_date' => 'date', 'decided_at' => 'datetime', 'note' => 'encrypted'];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::PENDING => 'Aguardando aprovação',
            self::APPROVED => 'Aprovado',
            self::REJECTED => 'Recusado',
            self::CANCELLED => 'Cancelado',
            default => $status,
        };
    }

    /** @return BelongsTo<Professional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
