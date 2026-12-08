<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * PIN offline (PBKDF2-SHA256). Identifica o operador no aparelho; controle fraco por desenho (1.9).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $membership_id
 * @property string $salt hex
 * @property string $hash hex
 * @property int $iterations
 */
class OfflinePin extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['salt', 'hash'];

    protected function casts(): array
    {
        return ['iterations' => 'integer'];
    }
}
