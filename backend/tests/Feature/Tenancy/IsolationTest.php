<?php

use App\Domain\Access\SystemRole;
use App\Models\Membership;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;

beforeEach(function () {
    ['org' => $this->orgA, 'owner' => $this->ownerA] = makeOrganization('A');
    ['org' => $this->orgB, 'owner' => $this->ownerB] = makeOrganization('B');
    $this->unitA = makeUnit($this->orgA, 'Unidade A');
    $this->unitB = makeUnit($this->orgB, 'Unidade B');
});

it('responde 404 ao acessar outra organização (não revela existência)', function () {
    $this->actingAs($this->ownerA)->getJson(api($this->orgB, '/units'))
        ->assertStatus(404)->assertJsonPath('error.code', 'not_found');
});

it('não encontra unidade de outra organização pelo caminho da própria', function () {
    $this->actingAs($this->ownerA)->getJson(api($this->orgA, "/units/{$this->unitB->id}"))->assertNotFound();
    $this->actingAs($this->ownerA)->patchJson(api($this->orgA, "/units/{$this->unitB->id}"), ['name' => 'Invasora'])->assertNotFound();

    expect($this->unitB->fresh()->name)->toBe('Unidade B');
});

it('lista somente unidades da própria organização', function () {
    $this->actingAs($this->ownerA)->getJson(api($this->orgA, '/units'))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->unitA->id);
});

it('vínculo desativado perde o acesso', function () {
    $manager = makeMember($this->orgA, SystemRole::Manager);
    inOrg($this->orgA, fn () => membershipOf($manager, $this->orgA)->forceFill(['status' => Membership::STATUS_DISABLED])->save());

    $this->actingAs($manager)->getJson(api($this->orgA, '/units'))->assertNotFound();
});

it('recusa perfil e unidade de outra organização ao convidar', function () {
    $this->actingAs($this->ownerA)->postJson(api($this->orgA, '/invitations'), [
        'name' => 'Fulano', 'email' => 'f@exemplo.com',
        'role_id' => roleId($this->orgB, SystemRole::Viewer), 'all_units' => true,
    ])->assertStatus(422)->assertJsonPath('error.code', 'role_not_found');

    $this->actingAs($this->ownerA)->postJson(api($this->orgA, '/invitations'), [
        'name' => 'Fulano', 'email' => 'f@exemplo.com',
        'role_id' => roleId($this->orgA, SystemRole::Viewer), 'all_units' => false,
        'unit_ids' => [$this->unitB->id],
    ])->assertStatus(422)->assertJsonPath('error.code', 'unit_not_found');
});

it('falha fechado quando um modelo é consultado sem contexto', function () {
    Unit::query()->get();
})->throws(LogicException::class);

it('impede gravar registro em outra organização (mesmo forçando o campo)', function () {
    inOrg($this->orgA, function () {
        $unit = new Unit(['name' => 'Intrusa', 'timezone' => 'America/Sao_Paulo']);
        $unit->organization_id = $this->orgB->id;
        $unit->save();
    });
})->throws(LogicException::class);

it('impede mover registro para outra organização', function () {
    inOrg($this->orgA, function () {
        $unit = Unit::query()->findOrFail($this->unitA->id);
        $unit->forceFill(['organization_id' => $this->orgB->id])->save();
    });
})->throws(LogicException::class);

it('limpa o contexto ao fim da requisição', function () {
    $this->actingAs($this->ownerA)->getJson(api($this->orgA, '/units'))->assertOk();

    expect(app(TenantContext::class)->has())->toBeFalse();
});
