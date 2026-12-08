<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Unit;
use Illuminate\Testing\TestResponse;

/** Entrega 1.13: cadeira do dia. */
function station(array $s, string $name, ?string $unitId = null): string
{
    return test()->postJson(api($s['org'], '/units/'.($unitId ?? $s['unit']->id).'/stations'), ['name' => $name])->assertCreated()->json('data.id');
}

function dayStation(array $s, array $query = []): TestResponse
{
    return test()->getJson(api($s['org'], '/queue/day-station?'.http_build_query(['unit_id' => $s['unit']->id] + $query)));
}

it('profissional define a própria cadeira, não a de outro; sugestão vem do último dia (D1–D4)', function () {
    $s = agendaScenario();
    $c1 = station($s, 'Cadeira 1');
    $c2 = station($s, 'Cadeira 2');
    $user = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    at('08:30');

    $this->actingAs($user);
    dayStation($s)->assertOk()->assertJsonPath('data.needs_choice', true)->assertJsonPath('data.suggested_station_id', null)
        ->assertJsonPath('data.professional_id', $s['joao'])->assertJsonCount(2, 'data.stations');
    $this->putJson(api($s['org'], '/queue/day-station'), ['unit_id' => $s['unit']->id, 'station_id' => $c2])->assertOk()
        ->assertJsonPath('data.station.name', 'Cadeira 2')->assertJsonPath('data.needs_choice', false);
    $this->putJson(api($s['org'], '/queue/day-station'), ['unit_id' => $s['unit']->id, 'professional_id' => $pedro, 'station_id' => $c1])->assertForbidden();
    expect(dayStation($s, ['professional_id' => $pedro])->json('data'))->toBeNull();

    $other = inOrg($s['org'], fn () => Unit::query()->create(['name' => 'Praia', 'timezone' => 'America/Sao_Paulo']));
    $this->actingAs($s['owner']);
    $foreign = station($s, 'Cadeira X', $other->id);
    $this->actingAs($user);
    $this->putJson(api($s['org'], '/queue/day-station'), ['unit_id' => $s['unit']->id, 'station_id' => $foreign])
        ->assertStatus(422)->assertJsonPath('error.code', 'station_not_found');

    // dia seguinte: pede de novo, com a do último dia sugerida
    $this->travel(1)->days();
    dayStation($s)->assertJsonPath('data.needs_choice', true)->assertJsonPath('data.suggested_station_id', $c2);

    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'professional.day_station_set')->firstOrFail());
    expect($log->new_values)->toBe(['station_id' => 'Cadeira 2']);
});

it('chamar sem cadeira usa a do dia; chamar com outra troca a do dia (D5–D6)', function () {
    $s = agendaScenario();
    $c1 = station($s, 'Cadeira 1');
    $c2 = station($s, 'Cadeira 2');
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    at('09:00');
    $this->putJson(api($s['org'], '/queue/day-station'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'station_id' => $c1])->assertOk();
    $this->putJson(api($s['org'], '/queue/day-station'), ['unit_id' => $s['unit']->id, 'professional_id' => $pedro, 'station_id' => $c1])
        ->assertOk()->assertJsonPath('data.shared_with', ['João S.']);
    $a = walkIn($s['org'], $s['unit']->id, 'Ana');
    walkIn($s['org'], $s['unit']->id, 'Bia');

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.station.id', $c1);
    $this->postJson(api($s['org'], "/visits/{$a}/transition"), ['action' => 'start'])->assertOk();
    $this->postJson(api($s['org'], "/visits/{$a}/transition"), ['action' => 'finish'])->assertOk();
    $this->postJson(api($s['org'], '/queue/call-next'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'station_id' => $c2, 'request_id' => (string) Str::uuid7()])
        ->assertOk()->assertJsonPath('data.station.id', $c2);
    dayStation($s, ['professional_id' => $s['joao']])->assertJsonPath('data.station.id', $c2);
    $board = collect($this->getJson(api($s['org'], '/queue?unit_id='.$s['unit']->id))->assertOk()->json('data.professionals'))->keyBy('id');
    expect($board[$s['joao']]['day_station_id'])->toBe($c2)->and($board[$pedro]['day_station_id'])->toBe($c1);
});
