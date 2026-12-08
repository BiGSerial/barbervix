<?php

use App\Domain\Access\SystemRole;

it('cria folga de dia inteiro no fuso da unidade', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $pro = $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/professionals'), ['display_name' => 'Ana', 'unit_ids' => [$unit->id]])->json('data.id');

    $this->postJson(api($org, '/time-blocks'), [
        'kind' => 'vacation', 'professional_id' => $pro, 'all_day' => true,
        'start_date' => '2027-01-10', 'end_date' => '2027-01-20',
    ])->assertCreated()
        ->assertJsonPath('data.kind_label', 'Férias')
        ->assertJsonPath('data.starts_at', '2027-01-10T03:00:00+00:00') // 00:00 em São Paulo
        ->assertJsonPath('data.period_label', '10/01/2027 a 20/01/2027');
});

it('aplica as regras de escopo de cada tipo', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $this->actingAs($owner)->withHeaders(SPA);

    $this->postJson(api($org, '/time-blocks'), ['kind' => 'day_off', 'unit_id' => $unit->id, 'all_day' => true, 'start_date' => '2027-01-10', 'end_date' => '2027-01-10'])
        ->assertStatus(422)->assertJsonPath('error.code', 'professional_required');
    $this->postJson(api($org, '/time-blocks'), ['kind' => 'block', 'unit_id' => $unit->id, 'all_day' => false, 'starts_at' => '2027-01-10T15:00', 'ends_at' => '2027-01-10T14:00'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_period');
    $this->postJson(api($org, '/time-blocks'), ['kind' => 'holiday', 'unit_id' => $unit->id, 'all_day' => true, 'start_date' => '2027-01-01', 'end_date' => '2028-06-01'])
        ->assertStatus(422)->assertJsonPath('error.code', 'period_too_long');
    $this->postJson(api($org, '/time-blocks'), ['kind' => 'holiday', 'unit_id' => $unit->id, 'all_day' => true, 'start_date' => '2027-01-01', 'end_date' => '2027-01-01'])
        ->assertCreated();
});

it('recepção bloqueia horário mas não lança férias', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $cashier = makeMember($org, SystemRole::Cashier);
    $pro = $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/professionals'), ['display_name' => 'Ana', 'unit_ids' => [$unit->id]])->json('data.id');

    $this->actingAs($cashier);
    $this->postJson(api($org, '/time-blocks'), ['kind' => 'vacation', 'professional_id' => $pro, 'all_day' => true, 'start_date' => '2027-01-10', 'end_date' => '2027-01-11'])->assertForbidden();
    $id = $this->postJson(api($org, '/time-blocks'), ['kind' => 'block', 'unit_id' => $unit->id, 'professional_id' => $pro, 'all_day' => false, 'starts_at' => '2027-01-10T14:00', 'ends_at' => '2027-01-10T15:00'])
        ->assertCreated()->json('data.id');

    $this->getJson(api($org, '/time-blocks?from=2027-01-01&to=2027-02-01'))->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.kinds.0.key', 'block');
    $this->deleteJson(api($org, "/time-blocks/{$id}"))->assertNoContent();
});

it('gerencia cadeiras com nome único por unidade', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $this->actingAs($owner)->withHeaders(SPA);

    $this->postJson(api($org, "/units/{$unit->id}/stations"), ['name' => 'Cadeira 1', 'sector' => 'Salão'])->assertCreated();
    $this->postJson(api($org, "/units/{$unit->id}/stations"), ['name' => 'cadeira 1'])->assertStatus(409);
    $this->getJson(api($org, "/units/{$unit->id}/stations"))->assertJsonCount(1, 'data');
});

it('perfis existentes recebem as permissões novas', function () {
    ['org' => $org] = makeOrganization();
    $cashier = makeMember($org, SystemRole::Cashier);

    $perms = $this->actingAs($cashier)->withHeaders(SPA)->getJson('/api/v1/me')->json('data.organizations.0.permissions');
    expect($perms)->toContain('blocks.manage', 'services.view')->not->toContain('schedules.manage');
});
