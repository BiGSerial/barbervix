<?php

namespace App\Support\Platform;

use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Str;

/** Administrador da plataforma Vixforge (S3). Concedido só por comando no servidor. */
final class PlatformAdmin
{
    public static function is(?User $user): bool
    {
        return $user !== null && Tenancy::centralDb()->table('platform_admins')->where('user_id', $user->id)->exists();
    }

    /**
     * Registra uma ação do painel na auditoria da plataforma (sem e-mail nem senha).
     *
     * @param  array<string, mixed>  $data
     */
    public static function audit(?User $actor, string $action, ?string $organizationId, array $data = []): void
    {
        Tenancy::centralDb()->table('platform_audit_logs')->insert([
            'id' => (string) Str::uuid7(), 'actor_id' => $actor?->id, 'action' => $action,
            'organization_id' => $organizationId, 'data' => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
