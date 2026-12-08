<?php

namespace App\Models;

use App\Domain\Access\Permission;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $key
 * @property string $name
 * @property bool $is_system
 * @property list<string> $permissions
 */
class Role extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['key', 'name', 'is_system', 'permissions'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'permissions' => 'array',
        ];
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission->value, $this->permissions, true);
    }

    /** O papel não concede nada além do que $other concede. */
    public function isSubsetOf(Role $other): bool
    {
        return array_diff($this->permissions, $other->permissions) === [];
    }
}
