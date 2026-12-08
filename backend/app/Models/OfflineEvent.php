<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Fato registrado offline, com o corpo assinado guardado como recebido (1.9).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $device_id
 * @property string|null $grant_id
 * @property int $sequence
 * @property string $prev_hash
 * @property string $hash
 * @property string $signature
 * @property string $body
 * @property string $type
 * @property array<string, mixed> $payload
 * @property string|null $operator_membership_id
 * @property Carbon|null $device_time
 * @property Carbon|null $estimated_at
 * @property Carbon $received_at
 * @property string $status
 * @property bool $flagged
 * @property string|null $error_code
 * @property string|null $message
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $resolution_note
 * @property-read OfflineDevice $device
 * @property-read Membership|null $operator
 * @property-read User|null $resolver
 */
class OfflineEvent extends Model
{
    use BelongsToOrganization;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    public const APPLIED = 'applied';

    public const REJECTED = 'rejected';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer', 'payload' => 'array', 'flagged' => 'boolean',
            'device_time' => 'datetime', 'estimated_at' => 'datetime', 'received_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<OfflineDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(OfflineDevice::class);
    }

    /** @return BelongsTo<Membership, $this> */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(Membership::class, 'operator_membership_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
