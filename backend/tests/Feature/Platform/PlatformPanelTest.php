<?php

use App\Mail\OwnerWelcomeMail;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** S3: painel Vixforge — só administradores da plataforma, só o registro central. */
function platformAdmin(): User
{
    ['owner' => $user] = makeOrganization('Vixforge Interna', 'admin@vixforge.test');
    Artisan::call('barbervix:platform-admin', ['email' => 'admin@vixforge.test']);

    return $user;
}

afterEach(function () {
    Tenancy::reset();
    foreach (Organization::query()->whereNotNull('database_name')->orWhereIn('db_status', ['failed', 'provisioning'])->get() as $org) {
        try {
            app(TenantDatabase::class)->drop($org);
        } catch (Throwable) {
        }
    }
});

it('quem não é administrador recebe 404 em todo o painel; o /me só indica o atalho', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->getJson('/api/v1/platform/organizations')->assertNotFound();
    $this->patchJson("/api/v1/platform/organizations/{$org->id}", ['unit_limit' => 1])->assertNotFound();
    $this->postJson("/api/v1/platform/organizations/{$org->id}/suspend", ['reason' => 'teste'])->assertNotFound();
    expect($this->getJson('/api/v1/me')->json('data.user.platform_admin'))->toBeFalse();

    $admin = platformAdmin();
    expect($this->actingAs($admin)->getJson('/api/v1/me')->json('data.user.platform_admin'))->toBeTrue();
    Artisan::call('barbervix:platform-admin', ['email' => 'admin@vixforge.test', '--revoke' => true]);
    $this->getJson('/api/v1/platform/organizations')->assertNotFound();
    expect(DB::table('platform_audit_logs')->pluck('action')->all())->toBe(['platform.admin_granted', 'platform.admin_revoked']);
});

it('cadastra barbearia com endereço validado, convite por e-mail para o dono e auditoria sem e-mail', function () {
    Mail::fake();
    $admin = platformAdmin();
    $this->actingAs($admin);
    $this->postJson('/api/v1/platform/organizations', ['name' => 'Navalha', 'owner_name' => 'Zé', 'owner_email' => 'ze@exemplo.com', 'subdomain' => 'admin'])
        ->assertStatus(422)->assertJsonPath('error.fields.subdomain.0', 'Este endereço é reservado.');
    $this->getJson('/api/v1/platform/subdomain-check?subdomain=Navalha')->assertOk()->assertJsonPath('data.available', true)
        ->assertJsonPath('data.address', 'navalha.barbervix.com.br');

    $created = $this->postJson('/api/v1/platform/organizations', ['name' => 'Navalha', 'owner_name' => 'Zé', 'owner_email' => 'ze@exemplo.com', 'subdomain' => 'Navalha'])
        ->assertCreated()->json('data');
    expect($created['subdomain'])->toBe('navalha')->and($created['situation'])->toBe('active')
        ->and($created['owner_account'])->toBe('new')->and($created)->not->toHaveKey('temporary_password')
        ->and($created['members'])->toBe(1);
    // P2: nenhuma senha na tela; o dono cria a dele pelo link (endereço da barbearia, uso único)
    Mail::assertQueued(OwnerWelcomeMail::class, fn ($m) => $m->hasTo('ze@exemplo.com') && $m->newAccount && str_contains($m->link, '/nova-senha/'));
    $this->getJson('/api/v1/platform/subdomain-check?subdomain=navalha')->assertJsonPath('data.available', false);

    // dono já com conta: nada muda nela
    $again = $this->postJson('/api/v1/platform/organizations', ['name' => 'Navalha 2', 'owner_name' => 'Outro', 'owner_email' => 'ze@exemplo.com', 'subdomain' => 'navalha-2'])
        ->assertCreated()->json('data');
    expect($again['owner_account'])->toBe('existing');
    Mail::assertQueued(OwnerWelcomeMail::class, fn ($m) => ! $m->newAccount && str_ends_with($m->link, '/entrar'));

    $log = DB::table('platform_audit_logs')->where('action', 'platform.organization_created')->get();
    expect($log)->toHaveCount(2)->and(json_encode($log))->not->toContain('ze@exemplo.com');

    $list = $this->getJson('/api/v1/platform/organizations?q=navalha')->assertOk()->json('data');
    expect(collect($list)->pluck('name')->all())->toBe(['Navalha 2', 'Navalha']);
    // o painel não vê dados da operação
    expect(array_keys($list[0]))->not->toContain('units', 'clients');
});

it('suspender barra a entrada e o endereço; reativar volta; estados repetidos dão 409', function () {
    $admin = platformAdmin();
    ['org' => $org, 'owner' => $owner] = makeOrganization('Barbearia X');
    $this->actingAs($admin)->postJson("/api/v1/platform/organizations/{$org->id}/suspend", ['reason' => 'Pedido da barbearia'])
        ->assertOk()->assertJsonPath('data.situation', 'suspended')->assertJsonPath('data.allowed_actions', ['edit', 'schedule_deletion', 'reactivate']);
    $this->postJson("/api/v1/platform/organizations/{$org->id}/suspend", ['reason' => 'de novo'])->assertStatus(409)
        ->assertJsonPath('error.code', 'organization_already_suspended');
    $this->getJson('http://barbearia-x.barbervix.com.br/api/v1/site')->assertJsonPath('data.available', false);

    $this->actingAs($owner)->getJson(api($org, '/units'))->assertNotFound();
    expect($this->getJson('/api/v1/me')->json('data.organizations'))->toBe([]);

    $this->actingAs($admin)->postJson("/api/v1/platform/organizations/{$org->id}/reactivate")->assertOk()->assertJsonPath('data.situation', 'active');
    $this->postJson("/api/v1/platform/organizations/{$org->id}/reactivate")->assertStatus(409);
    $this->actingAs($owner)->getJson(api($org, '/units'))->assertOk();
});

it('troca de endereço reserva o antigo por 90 dias; recursos e limite de unidades valem no servidor', function () {
    $admin = platformAdmin();
    ['org' => $org, 'owner' => $owner] = makeOrganization('Barbearia Y');
    $this->actingAs($admin)->patchJson("/api/v1/platform/organizations/{$org->id}", ['subdomain' => 'novo-y'])->assertOk()
        ->assertJsonPath('data.address', 'novo-y.barbervix.com.br');
    expect(DB::table('reserved_subdomains')->where('subdomain', 'barbearia-y')->value('organization_id'))->toBe($org->id);
    $this->getJson('http://barbearia-y.barbervix.com.br/api/v1/site')->assertJsonPath('data.canonical_host', 'novo-y.barbervix.com.br');
    // outra barbearia não pega o antigo; a própria pode voltar
    ['org' => $other] = makeOrganization('Outra');
    $this->patchJson("/api/v1/platform/organizations/{$other->id}", ['subdomain' => 'barbearia-y'])->assertStatus(422);
    $this->patchJson("/api/v1/platform/organizations/{$org->id}", ['subdomain' => 'barbearia-y'])->assertOk();

    // P6: desligar personalização
    $this->patchJson("/api/v1/platform/organizations/{$org->id}", ['features' => ['customization' => false]])->assertOk()
        ->assertJsonPath('data.features.0.enabled', false);
    $this->actingAs($owner)->patchJson(api($org, '/branding'), ['theme' => 'navy'])->assertStatus(403)->assertJsonPath('error.code', 'feature_unavailable');

    // P7: limite de unidades
    makeUnit($org, 'Centro');
    $this->actingAs($admin)->patchJson("/api/v1/platform/organizations/{$org->id}", ['unit_limit' => 0])->assertStatus(422);
    $this->patchJson("/api/v1/platform/organizations/{$org->id}", ['unit_limit' => 1])->assertOk()->assertJsonPath('data.unit_limit_warning', null);
    $this->actingAs($owner)->postJson(api($org, '/units'), ['name' => 'Bairro', 'timezone' => 'America/Sao_Paulo'])
        ->assertStatus(422)->assertJsonPath('error.code', 'unit_limit_reached');
    $this->actingAs($admin)->patchJson("/api/v1/platform/organizations/{$org->id}", ['unit_limit' => null])->assertOk();
    $this->actingAs($owner)->postJson(api($org, '/units'), ['name' => 'Bairro', 'timezone' => 'America/Sao_Paulo'])->assertCreated();
    $this->actingAs($admin)->patchJson("/api/v1/platform/organizations/{$org->id}", ['unit_limit' => 1])->assertOk()
        ->assertJsonPath('data.unit_limit_warning', 'Já tem 2 unidades, acima do limite: nenhuma nova poderá ser criada.');

    $changes = DB::table('platform_audit_logs')->where('action', 'platform.organization_updated')->where('organization_id', $org->id)->count();
    expect($changes)->toBe(6);
});

it('com bancos separados: criação falhou mostra o motivo sem segredo e "tentar de novo" conclui', function () {
    config(['tenancy.databases' => true]);
    $admin = platformAdmin();
    $key = config('tenancy.credentials_key');
    config(['tenancy.credentials_key' => null]); // força a falha
    $created = $this->actingAs($admin)->postJson('/api/v1/platform/organizations', ['name' => 'Falha', 'owner_name' => 'Zé', 'owner_email' => 'ze2@exemplo.com', 'subdomain' => 'falha'])
        ->assertCreated()->json('data');
    $org = Organization::query()->findOrFail($created['id']);
    expect($org->db_status)->toBe('failed');
    $row = collect($this->getJson('/api/v1/platform/organizations?situation=failed')->json('data'))->firstWhere('id', $org->id);
    expect($row['situation'])->toBe('failed')->and($row['allowed_actions'])->toContain('retry_provision')
        ->and($row['database'])->toStartWith('Falhou: ')->and($row['database'])->not->toContain('PASSWORD');

    config(['tenancy.credentials_key' => $key]);
    $this->postJson("/api/v1/platform/organizations/{$org->id}/retry")->assertOk()->assertJsonPath('data.situation', 'active');
    $this->postJson("/api/v1/platform/organizations/{$org->id}/retry")->assertStatus(409)->assertJsonPath('error.code', 'provision_not_failed');
    expect($org->refresh()->provision_owner_id)->toBeNull();
    // o dono entra na barbearia nova
    $owner = User::findByEmail('ze2@exemplo.com');
    $this->actingAs($owner)->getJson(api($org, '/units'))->assertStatus(403)->assertJsonPath('error.code', 'password_change_required');
    $owner->forceFill(['must_change_password' => false])->save();
    $this->getJson(api($org, '/units'))->assertOk();
});
