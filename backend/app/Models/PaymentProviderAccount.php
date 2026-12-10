<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Conta do estabelecimento na operadora (OAuth). O dinheiro é liquidado pela operadora direto
 * nessa conta; o BarberVix nunca recebe. Tokens cifrados com CHECKOUT_TOKEN_KEY, nunca serializados.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $provider
 * @property string $environment sandbox|production
 * @property string $external_user_id
 * @property string $access_token
 * @property string|null $refresh_token
 * @property string|null $scope
 * @property bool|null $live_mode
 * @property Carbon|null $expires_at
 * @property string $status active|expired|revoked
 * @property string|null $last_error
 * @property string|null $connected_by
 * @property Carbon|null $refreshed_at
 * @property Carbon $created_at
 */
class PaymentProviderAccount extends Model
{
    use BelongsToOrganization, HasUuids;

    public const ACTIVE = 'active';

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'refreshed_at' => 'datetime', 'live_mode' => 'boolean'];
    }

    public static function activeFor(string $provider, string $environment): ?self
    {
        return self::query()->where('provider', $provider)->where('environment', $environment)->where('status', self::ACTIVE)->first();
    }
}
