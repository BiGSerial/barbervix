<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Sessão da área do cliente (1.37, M1–M8). Só o hash do código fica guardado; o código vai num
 * cookie HttpOnly, nunca no armazenamento do navegador nem no service worker.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $client_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 */
class ClientSession extends Model
{
    use HasUuids, OnCentralConnection;

    public const UPDATED_AT = null;

    public const COOKIE = 'bvx_cliente';

    public const DAYS = 30;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
