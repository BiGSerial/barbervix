<?php

use App\Domain\Access\SystemRole;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\PrivateStorage;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 1.39: exclusão definitiva de uma barbearia pelo Painel BarberVix. */
function deletionAdmin(): User
{
    $admin = User::create(['name' => 'Equipe BarberVix', 'email' => 'equipe@barbervix.test', 'password' => 'segredo123', 'status' => User::STATUS_ACTIVE]);
    Artisan::call('barbervix:platform-admin', ['email' => 'equipe@barbervix.test']);

    return $admin;
}

/** Barbearia com unidade, logo, plano, cobrança, consumo, dono exclusivo e um gerente que também está em outra. */
function deletionScenario(): array
{
    ['org' => $org, 'owner' => $owner] = makeOrganization('Navalha', 'dono@navalha.test');
    $org->forceFill(['subdomain' => 'navalha', 'logo_path' => "branding/{$org->id}/logo.png"])->save();
    makeUnit($org);
    $manager = makeMember($org, SystemRole::Manager);
    ['org' => $other] = makeOrganization('Outra', 'dono@outra.test');
    inOrg($other, fn () => Membership::create(['user_id' => $manager->id, 'role_id' => roleId($other, SystemRole::Manager), 'all_units' => true, 'status' => 'active']));
    PrivateStorage::put("branding/{$org->id}/logo.png", 'png');
    PrivateStorage::put("documents/{$org->id}/2026/nota.pdf", 'pdf');
    PrivateStorage::put("documents/{$other->id}/2026/nota.pdf", 'pdf');
    $plan = Plan::query()->create(['name' => 'Pro', 'monthly_price_cents' => 9990]);
    Subscription::query()->create(['organization_id' => $org->id, 'plan_id' => $plan->id, 'billing_day' => 5, 'starts_on' => '2026-11-01']);
    Invoice::query()->create(['organization_id' => $org->id, 'period' => '2026-11-01', 'plan_name' => 'Pro', 'amount_cents' => 9990, 'due_on' => '2026-11-05', 'status' => 'paid']);
    DB::table('organization_usage_daily')->insert(['organization_id' => $org->id, 'day' => '2026-12-01', 'api_requests' => 10]);

    return compact('org', 'owner', 'manager', 'other');
}

beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

it('só agenda exclusão de barbearia suspensa, com o endereço digitado; cancelar e reativar voltam ao normal (X1–X3)', function () {
    ['org' => $org] = deletionScenario();
    $this->actingAs(deletionAdmin());

    $this->postJson("/api/v1/platform/organizations/{$org->id}/deletion", ['confirmation' => 'navalha'])
        ->assertStatus(409)->assertJsonPath('error.code', 'organization_not_suspended');
    $this->postJson("/api/v1/platform/organizations/{$org->id}/suspend", ['reason' => 'Contrato encerrado'])->assertOk();
    $this->postJson("/api/v1/platform/organizations/{$org->id}/deletion", ['confirmation' => 'outra'])
        ->assertStatus(422)->assertJsonPath('error.code', 'deletion_confirmation_mismatch');

    $row = $this->postJson("/api/v1/platform/organizations/{$org->id}/deletion", ['confirmation' => ' NAVALHA '])->assertOk()->json('data');
    expect($row['situation'])->toBe('deleting')->and($row['allowed_actions'])->toContain('cancel_deletion')->not->toContain('reactivate');
    expect($org->refresh()->deletion_scheduled_for->diffInDays(now(), true))->toBeGreaterThan(6.9);

    $this->postJson("/api/v1/platform/organizations/{$org->id}/reactivate")->assertStatus(409)->assertJsonPath('error.code', 'deletion_scheduled');
    Artisan::call('barbervix:organizations-purge'); // prazo não venceu: nada some
    expect($org->refresh()->closed_at)->toBeNull()->and(makeUnitCount($org))->toBe(1);

    $this->deleteJson("/api/v1/platform/organizations/{$org->id}/deletion")->assertOk()->assertJsonPath('data.situation', 'suspended');
    $this->postJson("/api/v1/platform/organizations/{$org->id}/reactivate")->assertOk()->assertJsonPath('data.situation', 'active');
    expect(DB::table('platform_audit_logs')->whereIn('action', ['platform.organization_deletion_scheduled', 'platform.organization_deletion_cancelled'])->count())->toBe(2);
});

function makeUnitCount(Organization $org): int
{
    return Tenancy::run($org, fn () => DB::table('units')->where('organization_id', $org->id)->count());
}

it('vencido o prazo, apaga operação, arquivos, vínculos e contas exclusivas; guarda só cobranças e auditoria (X4–X7)', function () {
    ['org' => $org, 'owner' => $owner, 'manager' => $manager, 'other' => $other] = deletionScenario();
    $admin = deletionAdmin();
    $this->actingAs($admin);
    $this->postJson("/api/v1/platform/organizations/{$org->id}/suspend", ['reason' => 'Contrato encerrado'])->assertOk();
    $this->postJson("/api/v1/platform/organizations/{$org->id}/deletion", ['confirmation' => 'navalha'])->assertOk();

    $this->travel(8)->days();
    Artisan::call('barbervix:organizations-purge');

    $org->refresh();
    expect($org->closed_at)->not->toBeNull()->and($org->db_status)->toBe('closed')->and($org->subdomain)->toBeNull()
        ->and($org->name)->toBe('Navalha');
    expect(makeUnitCount($org))->toBe(0)
        ->and(DB::table('memberships')->where('organization_id', $org->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $org->id)->count())->toBe(0)
        ->and(DB::table('organization_user')->where('organization_id', $org->id)->count())->toBe(0)
        ->and(Subscription::query()->where('organization_id', $org->id)->count())->toBe(0)
        ->and(DB::table('organization_usage_daily')->where('organization_id', $org->id)->count())->toBe(0)
        ->and(Invoice::query()->where('organization_id', $org->id)->count())->toBe(1); // X6
    Storage::disk(PrivateStorage::diskName())->assertMissing("branding/{$org->id}/logo.png");
    Storage::disk(PrivateStorage::diskName())->assertMissing("documents/{$org->id}/2026/nota.pdf");
    Storage::disk(PrivateStorage::diskName())->assertExists("documents/{$other->id}/2026/nota.pdf");

    // X5: conta só desta barbearia some (ou fica anônima); quem está em outra continua.
    $gone = User::query()->find($owner->id);
    expect($gone === null || ($gone->status === User::STATUS_DISABLED && $gone->name === 'Conta excluída' && User::findByEmail('dono@navalha.test') === null))->toBeTrue();
    expect(User::query()->find($manager->id)?->status)->toBe(User::STATUS_ACTIVE);
    expect(User::query()->find($admin->id))->not->toBeNull();

    $log = DB::table('platform_audit_logs')->where('action', 'platform.organization_deleted')->first();
    expect($log)->not->toBeNull()->and((string) $log->data)->not->toContain('dono@navalha.test');

    // X7: excluída sai da lista padrão, aparece no filtro e não aceita mais ações (cobrança antiga continua visível).
    expect(collect($this->getJson('/api/v1/platform/organizations')->json('data'))->pluck('id'))->not->toContain($org->id);
    $closed = $this->getJson('/api/v1/platform/organizations?situation=closed')->json('data');
    expect($closed)->toHaveCount(1)->and($closed[0]['situation'])->toBe('closed')->and($closed[0]['allowed_actions'])->toBe([]);
    $this->patchJson("/api/v1/platform/organizations/{$org->id}", ['subdomain' => 'nova'])->assertStatus(409)->assertJsonPath('error.code', 'organization_closed');
    $this->postJson("/api/v1/platform/organizations/{$org->id}/invoices")->assertStatus(409);
    expect($this->getJson("/api/v1/platform/organizations/{$org->id}/account")->assertOk()->json('data.invoices'))->toHaveCount(1);
    $this->actingAs($manager)->getJson(api($org, '/units'))->assertNotFound();
    $this->getJson(api($other, '/units'))->assertOk();
});

it('com banco por barbearia, o banco dela é apagado', function () {
    config(['tenancy.databases' => true]);
    try {
        ['org' => $org] = makeOrganization('Banco Proprio', 'dono@banco.test');
        $org->refresh();
        expect(TenantDatabase::exists($org))->toBeTrue();
        $this->actingAs(deletionAdmin());
        $this->postJson("/api/v1/platform/organizations/{$org->id}/suspend", ['reason' => 'Fim'])->assertOk();
        $this->postJson("/api/v1/platform/organizations/{$org->id}/deletion", ['confirmation' => $org->subdomain])->assertOk();
        $this->travel(8)->days();
        Artisan::call('barbervix:organizations-purge');
        expect($org->refresh()->db_status)->toBe('closed')->and(TenantDatabase::exists($org))->toBeFalse();
    } finally {
        Tenancy::reset();
        foreach (Organization::query()->whereNotNull('database_name')->get() as $o) {
            try {
                app(TenantDatabase::class)->drop($o);
            } catch (Throwable) {
            }
        }
    }
});
