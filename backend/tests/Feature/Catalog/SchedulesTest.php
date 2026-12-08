<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Database\QueryException;

/** @return array<string, mixed> */
function weekday(int $d, array $work = [], array $breaks = []): array
{
    $pairs = fn (array $list) => array_map(fn ($p) => ['start' => $p[0], 'end' => $p[1]], $list);

    return ['weekday' => $d, 'work' => $pairs($work), 'breaks' => $pairs($breaks)];
}

function professionalIn(Organization $org, User $owner, array $unitIds, string $name = 'João S.'): string
{
    return test()->actingAs($owner)->withHeaders(SPA)
        ->postJson(api($org, '/professionals'), ['display_name' => $name, 'unit_ids' => $unitIds])->json('data.id');
}

it('salva horário de funcionamento e recusa sobreposição', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);

    $this->actingAs($owner)->withHeaders(SPA)->putJson(api($org, "/units/{$unit->id}/hours"), ['days' => [
        ['weekday' => 1, 'intervals' => [['start' => '09:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '19:00']]],
        ['weekday' => 6, 'intervals' => [['start' => '08:00', 'end' => '14:00']]],
    ]])->assertOk()->assertJsonPath('data.days.1.intervals.1.start', '13:00')->assertJsonPath('data.days.0.intervals', []);

    $this->putJson(api($org, "/units/{$unit->id}/hours"), ['days' => [
        ['weekday' => 1, 'intervals' => [['start' => '09:00', 'end' => '12:00'], ['start' => '11:00', 'end' => '19:00']]],
    ]])->assertStatus(422)->assertJsonPath('error.code', 'intervals_overlap');

    $this->putJson(api($org, "/units/{$unit->id}/hours"), ['days' => [
        ['weekday' => 1, 'intervals' => [['start' => '19:00', 'end' => '09:00']]],
    ]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_interval');
});

it('expediente precisa caber no funcionamento e pausa no expediente', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $pro = professionalIn($org, $owner, [$unit->id]);
    $this->putJson(api($org, "/units/{$unit->id}/hours"), ['days' => [
        ['weekday' => 2, 'intervals' => [['start' => '09:00', 'end' => '19:00']]],
    ]])->assertOk();

    $put = fn (array $days) => $this->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $unit->id, 'days' => $days]);

    $put([weekday(2, [['08:00', '18:00']])])->assertStatus(422)->assertJsonPath('error.code', 'outside_unit_hours');
    $put([weekday(3, [['10:00', '18:00']])])->assertStatus(422)->assertJsonPath('error.code', 'outside_unit_hours');
    $put([weekday(2, [['09:00', '18:00']], [['18:00', '18:30']])])->assertStatus(422)->assertJsonPath('error.code', 'break_outside_work');

    $put([weekday(2, [['09:00', '18:00']], [['12:00', '13:00']])])->assertOk()
        ->assertJsonPath('data.days.2.work.0.end', '18:00')
        ->assertJsonPath('data.days.2.breaks.0.start', '12:00');

    expect(inOrg($org, fn () => AuditLog::query()->where('action', 'professional.schedule_updated')->count()))->toBe(1);
});

it('impede o mesmo profissional em duas unidades ao mesmo tempo', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $centro = makeUnit($org, 'Centro');
    $praia = makeUnit($org, 'Praia');
    $pro = professionalIn($org, $owner, [$centro->id, $praia->id]);

    $this->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $centro->id, 'days' => [weekday(1, [['09:00', '13:00']])]])->assertOk();
    $this->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $praia->id, 'days' => [weekday(1, [['12:00', '18:00']])]])
        ->assertStatus(409)->assertJsonPath('error.code', 'schedule_overlap');
    $this->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $praia->id, 'days' => [weekday(1, [['14:00', '18:00']])]])->assertOk();
});

it('o banco também barra sobreposição de expediente', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $pro = professionalIn($org, $owner, [$unit->id]);

    inOrg($org, function () use ($pro, $unit) {
        WorkSchedule::create(['professional_id' => $pro, 'unit_id' => $unit->id, 'weekday' => 1, 'kind' => 'work', 'start_min' => 540, 'end_min' => 720]);
        WorkSchedule::create(['professional_id' => $pro, 'unit_id' => $unit->id, 'weekday' => 1, 'kind' => 'work', 'start_min' => 700, 'end_min' => 800]);
    });
})->throws(QueryException::class);

it('expediente só em unidade onde o profissional atende e só com permissão', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $centro = makeUnit($org, 'Centro');
    $praia = makeUnit($org, 'Praia');
    $pro = professionalIn($org, $owner, [$centro->id]);
    $cashier = makeMember($org, SystemRole::Cashier);

    $this->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $praia->id, 'days' => [weekday(1, [['09:00', '12:00']])]])
        ->assertStatus(422)->assertJsonPath('error.code', 'professional_not_in_unit');

    $this->actingAs($cashier)->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $centro->id, 'days' => []])->assertForbidden();
});

it('avisa quando o novo horário da unidade deixa expediente de fora', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $pro = professionalIn($org, $owner, [$unit->id]);
    $this->putJson(api($org, "/professionals/{$pro}/schedule"), ['unit_id' => $unit->id, 'days' => [weekday(5, [['18:00', '21:00']])]])->assertOk();

    $this->putJson(api($org, "/units/{$unit->id}/hours"), ['days' => [
        ['weekday' => 5, 'intervals' => [['start' => '09:00', 'end' => '19:00']]],
    ]])->assertOk()->assertJsonCount(1, 'meta.warnings');
});
