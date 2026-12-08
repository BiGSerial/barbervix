<?php

namespace App\Models;

use App\Domain\Access\Permission;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Vínculo de um usuário com uma organização: papel + unidades acessíveis.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property string $role_id
 * @property bool $all_units
 * @property string $status
 * @property-read Role $role
 * @property-read User $user
 * @property-read Collection<int, Unit> $units
 */
class Membership extends Model
{
    use BelongsToOrganization, HasUuids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected $fillable = ['user_id', 'role_id', 'all_units', 'status'];

    protected function casts(): array
    {
        return ['all_units' => 'boolean'];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withoutGlobalScope('organization');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<Unit, $this> */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, 'membership_units')->withoutGlobalScope('organization');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasPermission(Permission $permission): bool
    {
        return $this->isActive() && $this->role->grants($permission);
    }

    public function canAccessUnit(Unit $unit): bool
    {
        if (! $this->isActive() || $unit->organization_id !== $this->organization_id) {
            return false;
        }

        return $this->all_units || $this->units->contains('id', $unit->id);
    }
}
