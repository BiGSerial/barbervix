<?php

use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Cenário padrão: segunda-feira 01/03/2027, 08:00 em São Paulo.
 * Centro abre seg 09–19; João trabalha 09–18 com pausa 12–13.
 * Corte 30 min (R$ 45), Barba 20 min + 10 de intervalo (R$ 35).
 *
 * @return array{org: Organization, owner: User, unit: Unit, corte: string, barba: string, joao: string, client: string}
 */
function agendaScenario(): array
{
    test()->travelTo(CarbonImmutable::parse('2027-03-01 08:00:00', 'America/Sao_Paulo'));
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $t = test()->actingAs($owner)->withHeaders(SPA);

    $t->putJson(api($org, "/units/{$unit->id}/hours"), ['days' => [['weekday' => 1, 'intervals' => [['start' => '09:00', 'end' => '19:00']]]]])->assertOk();
    $here = ['units' => [['unit_id' => $unit->id, 'price_cents' => null]]];
    $corte = $t->postJson(api($org, '/services'), ['name' => 'Corte', 'duration_min' => 30, 'price_cents' => 4500, ...$here])->json('data.id');
    $barba = $t->postJson(api($org, '/services'), ['name' => 'Barba', 'duration_min' => 20, 'buffer_min' => 10, 'price_cents' => 3500, ...$here])->json('data.id');
    $joao = professionalWith($org, 'João S.', [$unit->id], [$corte, $barba]);
    workMonday($org, $joao, $unit->id, [['09:00', '18:00']], [['12:00', '13:00']]);
    $client = $t->postJson(api($org, '/clients'), ['name' => 'Carlos Lima', 'phone' => '(27) 99999-8888'])->json('data.id');

    return compact('org', 'owner', 'unit', 'corte', 'barba', 'joao', 'client');
}

/** @param  list<string>  $unitIds  @param  list<string>  $serviceIds */
function professionalWith(Organization $org, string $name, array $unitIds, array $serviceIds): string
{
    return test()->postJson(api($org, '/professionals'), [
        'display_name' => $name, 'unit_ids' => $unitIds,
        'services' => array_map(fn ($id) => ['service_id' => $id, 'duration_min' => null], $serviceIds),
    ])->assertCreated()->json('data.id');
}

/** @param  list<array{0: string, 1: string}>  $work  @param  list<array{0: string, 1: string}>  $breaks */
function workMonday(Organization $org, string $professional, string $unitId, array $work, array $breaks = []): void
{
    $pairs = fn (array $l) => array_map(fn ($p) => ['start' => $p[0], 'end' => $p[1]], $l);
    test()->putJson(api($org, "/professionals/{$professional}/schedule"), [
        'unit_id' => $unitId, 'days' => [['weekday' => 1, 'work' => $pairs($work), 'breaks' => $pairs($breaks)]],
    ])->assertOk();
}

/** @param  list<string>  $services */
function slotsFor(Organization $org, string $unitId, array $services, ?string $professional = null, string $date = '2027-03-01'): array
{
    $query = http_build_query(array_filter(['unit_id' => $unitId, 'date' => $date, 'service_ids' => $services, 'professional_id' => $professional]));

    return test()->getJson(api($org, '/availability?'.$query))->assertOk()->json('data');
}

/** @param  array<string, mixed>  $extra */
function book(Organization $org, array $s, string $time, array $services, array $extra = []): TestResponse
{
    return test()->postJson(api($org, '/appointments'), [
        'unit_id' => $s['unit']->id, 'client_id' => $s['client'], 'service_ids' => $services,
        'date' => '2027-03-01', 'time' => $time, ...$extra,
    ]);
}

function at(string $time): void
{
    test()->travelTo(CarbonImmutable::parse("2027-03-01 {$time}:00", 'America/Sao_Paulo'));
}

function callNext(Organization $org, string $unitId, ?string $professionalId = null, ?string $requestId = null): TestResponse
{
    return test()->postJson(api($org, '/queue/call-next'), array_filter([
        'unit_id' => $unitId, 'professional_id' => $professionalId, 'request_id' => $requestId ?? (string) Str::uuid7(),
    ]));
}

function walkIn(Organization $org, string $unitId, string $name, ?string $professionalId = null): string
{
    return test()->postJson(api($org, '/visits'), array_filter(['unit_id' => $unitId, 'name' => $name, 'professional_id' => $professionalId]))
        ->assertCreated()->json('data.id');
}
