<?php

namespace App\Jobs;

use App\Actions\Demo\RestoreDemo;
use App\Actions\Organizations\CreateOrganization;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cria o banco da barbearia, roda as migrations e libera o endereço (ADR-0008). Cada passo verifica
 * se já foi feito, então pode ser repetido depois de uma falha.
 */
final class ProvisionTenant implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(public readonly string $organizationId, public readonly ?string $ownerId = null) {}

    public function handle(TenantDatabase $databases): void
    {
        $org = Organization::query()->findOrFail($this->organizationId);
        if ($org->db_status === 'ready') {
            return;
        }
        $org->forceFill(['db_status' => 'provisioning', 'provision_error' => null])->save();
        try {
            $databases->provision($org);
            $ownerId = $this->ownerId ?? $org->provision_owner_id;
            $owner = $ownerId === null ? null : User::query()->whereKey($ownerId)->first();
            if ($owner !== null) {
                Tenancy::run($org, fn () => app(CreateOrganization::class)->seed($org, $owner));
            }
            if ($org->demo) {
                $org->forceFill(['db_status' => 'ready'])->save(); // a restauração entra no banco já pronto
                app(RestoreDemo::class)($org, null); // S4: demonstração nasce com o cenário
            }
        } catch (Throwable $e) {
            // Sem DSN nem senha no registro: só a barbearia e o tipo do erro (ADR-0009).
            Log::error('Falha ao provisionar banco da barbearia', ['organization_id' => $org->id, 'error' => $e::class]);
            $org->forceFill(['db_status' => 'failed', 'provision_error' => mb_substr(class_basename($e).': '.self::safeMessage($e), 0, 200)])->save();

            throw $e;
        }
        $org->forceFill(['db_status' => 'ready', 'database_name' => TenantDatabase::nameFor($org), 'provisioned_at' => now(), 'provision_owner_id' => null])->save();
    }

    /** Mensagem sem senha: corta qualquer trecho de DSN ou PASSWORD. */
    private static function safeMessage(Throwable $e): string
    {
        return (string) preg_replace(['/PASSWORD\s+\'[^\']*\'/i', '/password=[^;\s]+/i'], ['PASSWORD ***', 'password=***'], $e->getMessage());
    }
}
