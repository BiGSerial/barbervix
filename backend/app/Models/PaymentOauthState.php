<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Autorização OAuth em andamento: state de uso único (só o hash) e PKCE cifrado.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property string $provider
 * @property string $environment
 * @property string $state_hash
 * @property string $code_verifier
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 */
class PaymentOauthState extends Model
{
    use BelongsToOrganization, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['code_verifier'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
