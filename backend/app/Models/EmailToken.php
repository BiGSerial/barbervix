<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Ficha enviada por e-mail (1.37): confirmar cadastro, criar nova senha, confirmar cliente.
 * Só o hash fica guardado; o que a pessoa digitou fica cifrado até a confirmação e some depois.
 *
 * @property string $id
 * @property string $purpose
 * @property string $token_hash
 * @property string|null $user_id
 * @property string|null $organization_id
 * @property array<string, mixed>|null $payload
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon $created_at
 */
class EmailToken extends Model
{
    use HasUuids, OnCentralConnection;

    public const ACCOUNT_SIGNUP = 'account_signup';

    public const PASSWORD_RESET = 'password_reset';

    public const CLIENT_SIGNUP = 'client_signup';

    public const CLIENT_LOGIN = 'client_login';

    /** Primeira senha do dono criado pela BarberVix (P2). */
    public const ACCOUNT_SETUP = 'account_setup';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /**
     * Cria a ficha e devolve o código que vai no link (só existe aqui e no e-mail).
     *
     * @param  array<string, mixed>|null  $payload
     * @return array{0: self, 1: string}
     */
    public static function issue(string $purpose, int $minutes, ?string $userId = null, ?string $organizationId = null, ?array $payload = null): array
    {
        $token = Str::random(48);
        $row = self::create([
            'purpose' => $purpose, 'token_hash' => self::hash($token), 'user_id' => $userId,
            'organization_id' => $organizationId, 'payload' => $payload, 'expires_at' => now()->addMinutes($minutes),
        ]);

        return [$row, $token];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Ficha válida (do propósito, não usada, no prazo) travada para uso, ou null. */
    public static function findUsable(string $purpose, string $token): ?self
    {
        if (strlen($token) !== 48) {
            return null;
        }

        return self::query()->where('purpose', $purpose)->where('token_hash', self::hash($token))
            ->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
    }

    /** Usada: o conteúdo digitado é apagado na hora (LGPD, minimização). */
    public function consume(): void
    {
        $this->forceFill(['used_at' => now(), 'payload' => null])->save();
    }
}
