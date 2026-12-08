<?php

use App\Domain\Access\SystemRole;
use App\Models\Unit;

beforeEach(function () {
    ['org' => $this->org, 'owner' => $this->owner] = makeOrganization();
});

it('cadastra e altera unidade', function () {
    $id = $this->actingAs($this->owner)->postJson(api($this->org, '/units'), [
        'name' => 'Centro', 'timezone' => 'America/Sao_Paulo', 'state' => 'ES',
        'latitude' => -20.3194, 'longitude' => -40.3378,
    ])->assertCreated()
        ->assertJsonPath('data.checkin_radius_m', 150)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.allowed_actions', ['update'])
        ->json('data.id');

    $this->actingAs($this->owner)->patchJson(api($this->org, "/units/{$id}"), ['checkin_radius_m' => 300, 'status' => 'inactive'])
        ->assertOk()->assertJsonPath('data.checkin_radius_m', 300)->assertJsonPath('data.status', 'inactive');
});

it('valida fuso, UF, raio e coordenadas', function () {
    $this->actingAs($this->owner)->postJson(api($this->org, '/units'), [
        'name' => 'X', 'timezone' => 'Marte/Base', 'state' => 'XX', 'latitude' => -20.3, 'checkin_radius_m' => 5,
    ])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['timezone', 'state', 'longitude', 'checkin_radius_m']]]);

    $id = makeUnit($this->org)->id;
    $this->actingAs($this->owner)->patchJson(api($this->org, "/units/{$id}"), ['latitude' => -20.3])
        ->assertStatus(422);
});

it('recusa nome de unidade repetido na organização', function () {
    makeUnit($this->org, 'Centro');

    $this->actingAs($this->owner)->postJson(api($this->org, '/units'), ['name' => 'centro', 'timezone' => 'America/Sao_Paulo'])
        ->assertStatus(409)->assertJsonPath('error.code', 'unit_name_taken');
});

it('ignora organization_id enviado pelo cliente', function () {
    ['org' => $other] = makeOrganization('Outra');

    $id = $this->actingAs($this->owner)->postJson(api($this->org, '/units'), [
        'name' => 'Centro', 'timezone' => 'America/Sao_Paulo', 'organization_id' => $other->id,
    ])->assertCreated()->json('data.id');

    expect(inOrg($this->org, fn () => Unit::query()->find($id))?->organization_id)->toBe($this->org->id);
});

it('gerente restrito não cria unidade nova', function () {
    $unit = makeUnit($this->org);
    $manager = makeMember($this->org, SystemRole::Manager, allUnits: false, units: [$unit]);

    $this->actingAs($manager)->postJson(api($this->org, '/units'), ['name' => 'Nova', 'timezone' => 'America/Sao_Paulo'])
        ->assertForbidden();
    $this->actingAs($manager)->patchJson(api($this->org, "/units/{$unit->id}"), ['name' => 'Centro 2'])->assertOk();
});

it('consulta pode ver mas não alterar unidades', function () {
    $unit = makeUnit($this->org);
    $viewer = makeMember($this->org, SystemRole::Viewer);

    $this->actingAs($viewer)->getJson(api($this->org, '/units'))->assertOk()->assertJsonPath('data.0.allowed_actions', []);
    $this->actingAs($viewer)->patchJson(api($this->org, "/units/{$unit->id}"), ['name' => 'Y'])->assertForbidden();
});
