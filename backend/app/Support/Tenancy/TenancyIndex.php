<?php

namespace App\Support\Tenancy;

use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Mantém o índice central (vínculos e convites) e o espelho de perfil no banco da barbearia (ADR-0008).
 * No banco único, o índice é gravado na mesma transação. Com bancos separados, depois que a
 * transação da barbearia confirma; se o central falhar, `barbervix:tenants-reindex` refaz.
 */
final class TenancyIndex
{
    public static function register(): void
    {
        Membership::creating(fn (Membership $m) => self::mirror($m));
        Membership::saved(fn (Membership $m) => self::afterCommit(fn () => self::membership($m)));
        Membership::deleted(fn (Membership $m) => self::afterCommit(fn () => Tenancy::centralDb()->table('organization_user')->where('membership_id', $m->id)->delete()));
        MemberInvitation::saved(fn (MemberInvitation $i) => self::afterCommit(fn () => self::invitation($i)));
        MemberInvitation::deleted(fn (MemberInvitation $i) => self::afterCommit(fn () => Tenancy::centralDb()->table('invitation_index')->where('invitation_id', $i->id)->delete()));
        User::updated(function (User $user) {
            if (Tenancy::enabled() && ! $user->mirror && $user->wasChanged(['name', 'status'])) {
                self::syncMirrors($user);
            }
        });
    }

    public static function membership(Membership $m): void
    {
        Tenancy::centralDb()->table('organization_user')->upsert([[
            'organization_id' => $m->organization_id, 'user_id' => $m->user_id, 'membership_id' => $m->id,
            'status' => $m->status, 'created_at' => now(), 'updated_at' => now(),
        ]], ['organization_id', 'user_id'], ['membership_id', 'status', 'updated_at']);
    }

    public static function invitation(MemberInvitation $i): void
    {
        Tenancy::centralDb()->table('invitation_index')->upsert([[
            'invitation_id' => $i->id, 'organization_id' => $i->organization_id, 'email_hash' => $i->email_hash,
            'status' => $i->status, 'expires_at' => $i->expires_at, 'created_at' => now(), 'updated_at' => now(),
        ]], ['invitation_id'], ['status', 'expires_at', 'updated_at']);
    }

    /**
     * Barbearias em que a conta tem vínculo ativo (sem abrir os bancos).
     *
     * @return list<string>
     */
    public static function organizationsOf(User $user): array
    {
        $ids = Tenancy::centralDb()->table('organization_user')->where('user_id', $user->id)
            ->where('status', Membership::STATUS_ACTIVE)->pluck('organization_id')->all();

        return array_values(array_map(fn ($id) => (string) $id, $ids));
    }

    public static function hasActiveMembership(string $organizationId, string $userId): bool
    {
        return Tenancy::centralDb()->table('organization_user')->where('organization_id', $organizationId)
            ->where('user_id', $userId)->where('status', Membership::STATUS_ACTIVE)->exists();
    }

    /**
     * Convites pendentes e válidos para o e-mail.
     *
     * @return array<string, string> convite => barbearia
     */
    public static function pendingInvitations(string $emailHash): array
    {
        return Tenancy::centralDb()->table('invitation_index')->where('email_hash', $emailHash)
            ->where('status', MemberInvitation::PENDING)->where('expires_at', '>', now())
            ->orderBy('created_at')->pluck('organization_id', 'invitation_id')->map(fn ($id) => (string) $id)->all();
    }

    /** Espelho de perfil no banco da barbearia: só id, nome e situação (nunca e-mail ou senha). */
    private static function mirror(Membership $m): void
    {
        if (! Tenancy::enabled()) {
            return;
        }
        $user = User::query()->findOrFail($m->user_id);
        $m->getConnection()->table('users')->upsert([[
            'id' => $user->id, 'name' => $user->name, 'status' => $user->status, 'mirror' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['id'], ['name', 'status', 'updated_at']);
    }

    private static function syncMirrors(User $user): void
    {
        $orgs = Organization::query()->whereIn('id', Tenancy::centralDb()->table('organization_user')->where('user_id', $user->id)->pluck('organization_id'))
            ->where('db_status', 'ready')->get();
        foreach ($orgs as $org) {
            Tenancy::run($org, fn () => DB::table('users')->where('id', $user->id)->where('mirror', true)
                ->update(['name' => $user->name, 'status' => $user->status, 'updated_at' => now()]));
        }
    }

    private static function afterCommit(callable $callback): void
    {
        if (Tenancy::enabled()) {
            DB::connection(TenantDatabase::CONNECTION)->afterCommit($callback);
        } else {
            $callback();
        }
    }
}
