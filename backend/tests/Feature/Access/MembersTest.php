<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;

beforeEach(function () {
    ['org' => $this->org, 'owner' => $this->owner] = makeOrganization();
    $this->centro = makeUnit($this->org, 'Centro');
    $this->praia = makeUnit($this->org, 'Praia');
});

it('cadastra membro com senha provisória exibida uma única vez', function () {
    $response = $this->actingAs($this->owner)->postJson(api($this->org, '/members'), [
        'name' => 'Ana Barbeira', 'email' => 'ana@exemplo.com',
        'role_id' => roleId($this->org, SystemRole::Professional),
        'all_units' => false, 'unit_ids' => [$this->centro->id],
    ])->assertCreated()
        ->assertJsonPath('data.role.key', 'professional')
        ->assertJsonPath('data.units.0.id', $this->centro->id)
        ->assertJsonPath('meta.existing_user', false);

    $password = $response->json('meta.temporary_password');
    expect($password)->toBeString()->toHaveLength(12);

    $user = User::findByEmail('ana@exemplo.com');
    expect($user->must_change_password)->toBeTrue();

    $this->actingAs($this->owner)->getJson(api($this->org, '/members/'.$response->json('data.id')))
        ->assertOk()->assertJsonMissingPath('meta.temporary_password');
});

it('vincula usuário já existente sem trocar a senha dele', function () {
    ['owner' => $other] = makeOrganization('Outra', 'existente@exemplo.com');

    $this->actingAs($this->owner)->postJson(api($this->org, '/members'), [
        'name' => 'Ignorado', 'email' => 'existente@exemplo.com',
        'role_id' => roleId($this->org, SystemRole::Viewer), 'all_units' => true,
    ])->assertCreated()->assertJsonPath('meta.temporary_password', null)->assertJsonPath('meta.existing_user', true);

    expect(password_verify('Senha12345', $other->fresh()->password))->toBeTrue();
});

it('recusa membro duplicado', function () {
    $payload = ['name' => 'Bia', 'email' => 'bia@exemplo.com', 'role_id' => roleId($this->org, SystemRole::Viewer), 'all_units' => true];
    $this->actingAs($this->owner)->postJson(api($this->org, '/members'), $payload)->assertCreated();
    $this->actingAs($this->owner)->postJson(api($this->org, '/members'), $payload)
        ->assertStatus(409)->assertJsonPath('error.code', 'member_exists');
});

it('profissional não administra equipe nem unidades', function () {
    $pro = makeMember($this->org, SystemRole::Professional);

    $this->actingAs($pro)->getJson(api($this->org, '/members'))->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    $this->actingAs($pro)->postJson(api($this->org, '/units'), ['name' => 'Nova', 'timezone' => 'America/Sao_Paulo'])->assertForbidden();
    $this->actingAs($pro)->getJson(api($this->org, '/audit-logs'))->assertForbidden();
});

it('caixa vê a equipe sem e-mails (minimização)', function () {
    $cashier = makeMember($this->org, SystemRole::Cashier);

    $response = $this->actingAs($cashier)->getJson(api($this->org, '/members'))->assertOk();

    expect(collect($response->json('data'))->pluck('user.email')->filter()->all())->toBe([])
        ->and(collect($response->json('data'))->pluck('allowed_actions')->flatten()->all())->toBe([]);
});

it('gerente não concede perfil de proprietário', function () {
    $manager = makeMember($this->org, SystemRole::Manager);

    $this->actingAs($manager)->postJson(api($this->org, '/members'), [
        'name' => 'Sócio', 'email' => 'socio@exemplo.com',
        'role_id' => roleId($this->org, SystemRole::Owner), 'all_units' => true,
    ])->assertForbidden()->assertJsonPath('error.code', 'role_escalation');
});

it('gerente não altera o acesso do proprietário', function () {
    $manager = makeMember($this->org, SystemRole::Manager);
    $ownerMembership = membershipOf($this->owner, $this->org);

    $this->actingAs($manager)->patchJson(api($this->org, "/members/{$ownerMembership->id}"), ['status' => 'disabled'])
        ->assertForbidden()->assertJsonPath('error.code', 'insufficient_role');
});

it('ninguém altera o próprio acesso', function () {
    $ownerMembership = membershipOf($this->owner, $this->org);

    $this->actingAs($this->owner)->patchJson(api($this->org, "/members/{$ownerMembership->id}"), [
        'role_id' => roleId($this->org, SystemRole::Viewer),
    ])->assertForbidden()->assertJsonPath('error.code', 'cannot_edit_self');
});

it('proprietário pode desativar outro proprietário', function () {
    $second = makeMember($this->org, SystemRole::Owner);
    $firstMembership = membershipOf($this->owner, $this->org);

    $this->actingAs($second)->patchJson(api($this->org, "/members/{$firstMembership->id}"), ['status' => 'disabled'])
        ->assertOk()->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.allowed_actions', ['update', 'enable']);
});

it('recusa remover o último proprietário ativo', function () {
    // Perfil com todas as permissões, mas que não é "proprietário" (ex.: perfil personalizado futuro).
    $partnerRole = inOrg($this->org, fn () => Role::create([
        'key' => 'socio', 'name' => 'Sócio', 'is_system' => false, 'permissions' => Permission::values(),
    ]));
    $partner = makeMember($this->org, SystemRole::Viewer);
    inOrg($this->org, fn () => membershipOf($partner, $this->org)->forceFill(['role_id' => $partnerRole->id])->save());

    $ownerMembership = membershipOf($this->owner, $this->org);

    $this->actingAs($partner)->patchJson(api($this->org, "/members/{$ownerMembership->id}"), ['status' => 'disabled'])
        ->assertStatus(409)->assertJsonPath('error.code', 'last_owner');
    $this->actingAs($partner)->patchJson(api($this->org, "/members/{$ownerMembership->id}"), [
        'role_id' => roleId($this->org, SystemRole::Manager),
    ])->assertStatus(409)->assertJsonPath('error.code', 'last_owner');

    expect(membershipOf($this->owner, $this->org)->status)->toBe(Membership::STATUS_ACTIVE);
});

it('gerente restrito a uma unidade só vê e concede essa unidade', function () {
    $manager = makeMember($this->org, SystemRole::Manager, allUnits: false, units: [$this->centro]);

    $this->actingAs($manager)->getJson(api($this->org, '/units'))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->centro->id)
        ->assertJsonPath('meta.allowed_actions', []);
    $this->actingAs($manager)->getJson(api($this->org, '/members'))
        ->assertJsonPath('meta.allowed_actions', ['create'])->assertJsonPath('meta.can_grant_all_units', false);
    $this->actingAs($manager)->getJson(api($this->org, "/units/{$this->praia->id}"))->assertNotFound();

    $base = ['name' => 'Caixa', 'email' => 'caixa@exemplo.com', 'role_id' => roleId($this->org, SystemRole::Cashier)];

    $this->actingAs($manager)->postJson(api($this->org, '/members'), $base + ['all_units' => true])
        ->assertForbidden()->assertJsonPath('error.code', 'unit_escalation');
    $this->actingAs($manager)->postJson(api($this->org, '/members'), $base + ['all_units' => false, 'unit_ids' => [$this->praia->id]])
        ->assertForbidden()->assertJsonPath('error.code', 'unit_escalation');
    $this->actingAs($manager)->postJson(api($this->org, '/members'), $base + ['all_units' => false, 'unit_ids' => [$this->centro->id]])
        ->assertCreated();
});

it('informa as ações permitidas calculadas no servidor', function () {
    $manager = makeMember($this->org, SystemRole::Manager);
    $pro = makeMember($this->org, SystemRole::Professional);

    $response = $this->actingAs($manager)->getJson(api($this->org, '/members'))->assertOk();
    $byUser = collect($response->json('data'))->keyBy('user.id');

    expect($byUser[$this->owner->id]['allowed_actions'])->toBe([])
        ->and($byUser[$manager->id]['allowed_actions'])->toBe([])
        ->and($byUser[$manager->id]['is_me'])->toBeTrue()
        ->and($byUser[$pro->id]['allowed_actions'])->toBe(['update', 'disable']);

    $roles = collect($this->actingAs($manager)->getJson(api($this->org, '/roles'))->json('data'))->keyBy('key');
    expect($roles['owner']['assignable'])->toBeFalse()->and($roles['cashier']['assignable'])->toBeTrue();
});
