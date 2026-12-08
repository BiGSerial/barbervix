<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;

it('cadastra serviço com preço por unidade e audita mudança de preço', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $centro = makeUnit($org, 'Centro');
    $praia = makeUnit($org, 'Praia');

    $res = $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/services'), [
        'name' => 'Corte', 'duration_min' => 30, 'price_cents' => 4500,
        'units' => [['unit_id' => $centro->id, 'price_cents' => null], ['unit_id' => $praia->id, 'price_cents' => 5500]],
    ])->assertCreated()->assertJsonPath('data.price_label', 'R$ 45,00');

    $units = collect($res->json('data.units'))->keyBy('name');
    expect($units['Centro']['effective_price_cents'])->toBe(4500)
        ->and($units['Praia']['effective_price_label'])->toBe('R$ 55,00');

    $id = $res->json('data.id');
    $this->patchJson(api($org, "/services/{$id}"), ['price_cents' => 5000])->assertOk();

    $log = inOrg($org, fn () => AuditLog::query()->where('action', 'service.updated')->first());
    expect($log->old_values)->toBe(['price_cents' => 4500])->and($log->new_values)->toBe(['price_cents' => 5000]);
});

it('valida duração, preço e nome repetido', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA);

    $this->postJson(api($org, '/services'), ['name' => 'X', 'duration_min' => 7, 'price_cents' => -1])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['duration_min', 'price_cents']]]);

    $this->postJson(api($org, '/services'), ['name' => 'Barba', 'duration_min' => 20, 'price_cents' => 3000])->assertCreated();
    $this->postJson(api($org, '/services'), ['name' => 'BARBA', 'duration_min' => 20, 'price_cents' => 3000])
        ->assertStatus(409)->assertJsonPath('error.code', 'service_name_taken');
});

it('recepção vê serviços mas não altera', function () {
    ['org' => $org] = makeOrganization();
    $cashier = makeMember($org, SystemRole::Cashier);

    $this->actingAs($cashier)->withHeaders(SPA)->getJson(api($org, '/services'))
        ->assertOk()->assertJsonPath('meta.allowed_actions', []);
    $this->postJson(api($org, '/services'), ['name' => 'Corte', 'duration_min' => 30, 'price_cents' => 100])->assertForbidden();
});

it('gerente com acesso restrito não mexe no preço de unidade que não acessa', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $centro = makeUnit($org, 'Centro');
    $praia = makeUnit($org, 'Praia');
    $manager = makeMember($org, SystemRole::Manager, false, [$centro]);

    $id = $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/services'), [
        'name' => 'Corte', 'duration_min' => 30, 'price_cents' => 4500,
        'units' => [['unit_id' => $centro->id, 'price_cents' => null], ['unit_id' => $praia->id, 'price_cents' => 6000]],
    ])->json('data.id');

    // Envia só o Centro: a Praia (fora do acesso) precisa continuar como estava.
    $this->actingAs($manager)->patchJson(api($org, "/services/{$id}"), [
        'units' => [['unit_id' => $centro->id, 'price_cents' => 4000]],
    ])->assertOk()->assertJsonCount(1, 'data.units');

    $this->patchJson(api($org, "/services/{$id}"), ['units' => [['unit_id' => $praia->id, 'price_cents' => 1]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'unit_not_found');

    $all = $this->actingAs($owner)->getJson(api($org, '/services'))->json('data.0.units');
    expect(collect($all)->pluck('effective_price_cents', 'name')->all())->toBe(['Centro' => 4000, 'Praia' => 6000]);
});
