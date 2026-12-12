<?php

namespace App\Actions\Platform;

use App\Domain\Demo\OrganizationWiper;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\PrivateStorage;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 1.39: exclusão definitiva de uma barbearia (cliente) pelo Painel BarberVix.
 *
 * X1 só suspensa; X2 confirmação digitando o endereço; X3 prazo de 7 dias para cancelar;
 * X4 apaga banco/operação, arquivos, vínculos, fichas e consumo; X5 contas só desta barbearia são
 * apagadas (ou anonimizadas, se algo ainda as referencia); X6 ficam só as cobranças e a auditoria.
 */
final class DeleteOrganization
{
    public const GRACE_DAYS = 7;

    /** Pastas da barbearia no disco privado. */
    private const FOLDERS = ['branding', 'client-photos', 'promotions', 'documents', 'exports'];

    public function __construct(private readonly OrganizationWiper $wiper, private readonly TenantDatabase $databases) {}

    public function schedule(User $actor, Organization $organization, string $confirmation): Organization
    {
        return Tenancy::centralDb()->transaction(function () use ($actor, $organization, $confirmation) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $this->assertNotClosed($org);
            if ($org->status !== Organization::STATUS_SUSPENDED) {
                throw new BusinessRuleException('organization_not_suspended', 'Suspenda a barbearia antes de agendar a exclusão.', 409);
            }
            if ($org->deletion_scheduled_for !== null) {
                throw new BusinessRuleException('deletion_already_scheduled', 'A exclusão desta barbearia já está agendada.', 409);
            }
            if (mb_strtolower(trim($confirmation)) !== mb_strtolower(self::confirmationWord($org))) {
                throw new BusinessRuleException('deletion_confirmation_mismatch', 'Digite o endereço da barbearia exatamente como aparece para confirmar.', 422,
                    ['confirmation' => ['Não confere com o endereço da barbearia.']]);
            }
            $org->forceFill(['deletion_scheduled_for' => now()->addDays(self::GRACE_DAYS), 'deletion_requested_by' => $actor->id])->save();
            PlatformAdmin::audit($actor, 'platform.organization_deletion_scheduled', $org->id, ['apagar_em' => $org->deletion_scheduled_for?->toIso8601String()]);

            return $org;
        });
    }

    public function cancel(User $actor, Organization $organization): Organization
    {
        return Tenancy::centralDb()->transaction(function () use ($actor, $organization) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $this->assertNotClosed($org);
            if ($org->deletion_scheduled_for === null) {
                throw new BusinessRuleException('deletion_not_scheduled', 'Esta barbearia não tem exclusão agendada.', 409);
            }
            $org->forceFill(['deletion_scheduled_for' => null, 'deletion_requested_by' => null])->save();
            PlatformAdmin::audit($actor, 'platform.organization_deletion_cancelled', $org->id);

            return $org;
        });
    }

    /** Palavra que a equipe digita para confirmar: o endereço (ou o nome, se não houver endereço). */
    public static function confirmationWord(Organization $org): string
    {
        return $org->subdomain ?? $org->name;
    }

    /**
     * X4–X6: apaga de vez. Chamado pelo comando agendado quando o prazo vence (nunca pela tela).
     *
     * @return array{users_deleted: int, users_anonymized: int}
     */
    public function purge(Organization $organization): array
    {
        $org = Organization::query()->findOrFail($organization->id);
        if ($org->closed_at !== null) {
            return ['users_deleted' => 0, 'users_anonymized' => 0];
        }
        if ($org->status !== Organization::STATUS_SUSPENDED || $org->deletion_scheduled_for === null || $org->deletion_scheduled_for->isFuture()) {
            throw new BusinessRuleException('deletion_not_due', 'A exclusão desta barbearia não está vencida.', 409);
        }
        $lock = Cache::lock('org-purge:'.$org->id, 900);
        if (! $lock->get()) {
            throw new BusinessRuleException('deletion_running', 'A exclusão já está em andamento.', 409);
        }
        @set_time_limit(600);
        try {
            $memberIds = Tenancy::centralDb()->table('organization_user')->where('organization_id', $org->id)->distinct()->pluck('user_id')->map(fn ($id) => (string) $id)->all();

            // Operação: banco próprio inteiro, ou as linhas desta barbearia no banco único.
            if (Tenancy::enabled() && $org->database_name !== null) {
                $this->databases->drop($org);
            } elseif (! Tenancy::enabled()) {
                DB::transaction(fn () => $this->wiper->wipe($org->id));
            }

            foreach (self::FOLDERS as $folder) {
                PrivateStorage::disk()->deleteDirectory($folder.'/'.$org->id);
            }

            $result = Tenancy::centralDb()->transaction(function () use ($org, $memberIds) {
                // Fichas, pedidos e demais linhas da barbearia no central (o wiper preserva o registro e as cobranças).
                if (Tenancy::enabled()) {
                    $this->wiper->wipe($org->id);
                }
                foreach (['organization_user', 'invitation_index', 'reserved_subdomains', 'subscriptions', 'organization_usage_daily', 'mail_deliveries'] as $table) {
                    Tenancy::centralDb()->table($table)->where('organization_id', $org->id)->delete();
                }
                $users = $this->removeExclusiveAccounts($memberIds);
                // X6: fica só a marca do cliente (nome e datas) para as cobranças e a auditoria.
                $org->forceFill([
                    'subdomain' => null, 'display_name' => null, 'logo_path' => null, 'logo_updated_at' => null, 'pricing' => null, 'features' => null,
                    'site_enabled' => false, 'unit_limit' => null, 'database_name' => null, 'db_status' => 'closed', 'closed_at' => now(),
                    'deletion_scheduled_for' => null, 'provision_error' => null,
                ])->save();
                PlatformAdmin::audit(null, 'platform.organization_deleted', $org->id, [
                    'contas_apagadas' => $users['users_deleted'], 'contas_anonimizadas' => $users['users_anonymized'],
                    'pedida_por' => $org->deletion_requested_by,
                ]);

                return $users;
            });

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * X5: contas que só participavam desta barbearia. Apagadas; se outra tabela ainda as referencia
     * (registro assinado em outra barbearia, por exemplo), ficam anônimas e sem acesso.
     *
     * @param  array<int, string>  $userIds
     * @return array{users_deleted: int, users_anonymized: int}
     */
    private function removeExclusiveAccounts(array $userIds): array
    {
        $deleted = 0;
        $anonymized = 0;
        foreach ($userIds as $id) {
            $user = User::query()->find($id);
            if ($user === null || PlatformAdmin::is($user)
                || Tenancy::centralDb()->table('organization_user')->where('user_id', $id)->exists()) {
                continue; // equipe BarberVix ou ainda em outra barbearia: a conta continua
            }
            $photo = $user->photo_path;
            try {
                Tenancy::centralDb()->transaction(function () use ($user) {
                    $user->tokens()->delete();
                    $user->delete();
                });
                $deleted++;
            } catch (QueryException) {
                $user->tokens()->delete();
                $user->forceFill([
                    'name' => 'Conta excluída', 'email' => 'excluida-'.Str::uuid7().'@contas.invalid', 'password' => Str::random(64),
                    'status' => User::STATUS_DISABLED, 'photo_path' => null, 'preferences' => [], 'must_change_password' => false,
                ])->save();
                $anonymized++;
            }
            PrivateStorage::disk()->deleteDirectory('photos/'.$id);
            if ($photo !== null) {
                PrivateStorage::disk()->delete($photo);
            }
        }

        return ['users_deleted' => $deleted, 'users_anonymized' => $anonymized];
    }

    /** 1.39 (X7): nenhuma ação do painel muda uma barbearia já excluída (só as cobranças dela seguem). */
    public static function assertOpen(Organization $org): void
    {
        if ($org->closed_at !== null) {
            throw new BusinessRuleException('organization_closed', 'Esta barbearia já foi excluída.', 409);
        }
    }

    private function assertNotClosed(Organization $org): void
    {
        if ($org->closed_at !== null) {
            throw new BusinessRuleException('organization_closed', 'Esta barbearia já foi excluída.', 409);
        }
    }
}
