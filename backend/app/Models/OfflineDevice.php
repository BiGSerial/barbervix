<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Aparelho de contingência da unidade (1.9). Guarda só a chave pública.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $unit_id
 * @property string $name
 * @property string $public_key
 * @property string $status
 * @property int $last_sequence
 * @property string $last_hash
 * @property string|null $registered_by
 * @property Carbon|null $last_sync_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property-read Unit $unit
 * @property-read User|null $registrar
 */
class OfflineDevice extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    public const REVOKED = 'revoked';

    public const BLOCKED = 'blocked';

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['public_key'];

    protected $attributes = ['status' => self::ACTIVE, 'last_sequence' => 0, 'last_hash' => '0000000000000000000000000000000000000000000000000000000000000000'];

    protected function casts(): array
    {
        return ['last_sequence' => 'integer', 'last_sync_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::ACTIVE => 'Ativo',
            self::REVOKED => 'Revogado',
            self::BLOCKED => 'Bloqueado (diário inconsistente)',
            default => $status,
        };
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<User, $this> */
    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
