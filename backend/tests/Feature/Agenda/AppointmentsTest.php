<?php

use App\Domain\Access\SystemRole;
use App\Models\Appointment;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

it('agenda com preço e duração congelados', function () {
    $s = agendaScenario();
    $res = book($s['org'], $s, '09:00', [$s['corte'], $s['barba']], ['note' => 'Prefere máquina 2'])->assertCreated()
        ->assertJsonPath('data.professional.name', 'João S.')
        ->assertJsonPath('data.time', '09:00')
        ->assertJsonPath('data.duration_min', 50)
        ->assertJsonPath('data.estimated_total_label', 'R$ 80,00')
        ->assertJsonPath('data.allowed_actions', ['reschedule', 'cancel', 'check_in', 'check_in_link']);

    // Mudar o preço depois não altera o agendamento.
    $this->patchJson(api($s['org'], "/services/{$s['corte']}"), ['price_cents' => 9900])->assertOk();
    $this->getJson(api($s['org'], '/appointments/'.$res->json('data.id')))->assertJsonPath('data.estimated_total_label', 'R$ 80,00');

    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'appointment.created')->count()))->toBe(1);
});

it('recusa horário ocupado e o banco barra a dupla reserva', function () {
    $s = agendaScenario();
    book($s['org'], $s, '10:00', [$s['corte']])->assertCreated();
    book($s['org'], $s, '10:00', [$s['corte']])->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');
    book($s['org'], $s, '10:15', [$s['corte']])->assertStatus(409);

    // Mesmo pulando a checagem da aplicação, o banco recusa (EXCLUDE gist).
    $first = inOrg($s['org'], fn () => Appointment::query()->firstOrFail());
    inOrg($s['org'], fn () => Appointment::create([
        'unit_id' => $first->unit_id, 'professional_id' => $first->professional_id, 'client_id' => $first->client_id,
        'starts_at' => $first->starts_at->copy()->addMinutes(10), 'ends_at' => $first->ends_at->copy()->addMinutes(10),
        'blocked_until' => $first->ends_at->copy()->addMinutes(10), 'estimated_total_cents' => 0,
    ]));
})->throws(QueryException::class);

it('não aceita horário fora da grade nem fora do expediente', function () {
    $s = agendaScenario();
    book($s['org'], $s, '09:05', [$s['corte']])->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');
    book($s['org'], $s, '12:00', [$s['corte']])->assertStatus(409);
    book($s['org'], $s, '07:00', [$s['corte']])->assertStatus(409);
});

it('é idempotente pelo id enviado', function () {
    $s = agendaScenario();
    $id = (string) Str::uuid7();
    book($s['org'], $s, '09:00', [$s['corte']], ['id' => $id])->assertCreated()->assertJsonPath('data.id', $id);
    book($s['org'], $s, '09:00', [$s['corte']], ['id' => $id])->assertOk()->assertJsonPath('data.id', $id);
    expect(inOrg($s['org'], fn () => Appointment::query()->count()))->toBe(1);

    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier);
    book($s['org'], $s, '11:00', [$s['corte']], ['id' => $id])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_id');
});

it('"qualquer profissional" escolhe quem tem menos agendamentos no dia', function () {
    $s = agendaScenario();
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $pedro, $s['unit']->id, [['09:00', '18:00']]);

    // Empate: vence a ordem alfabética (João).
    book($s['org'], $s, '09:00', [$s['corte']])->assertJsonPath('data.professional.name', 'João S.');
    book($s['org'], $s, '10:00', [$s['corte']])->assertJsonPath('data.professional.name', 'Pedro');
});

it('remarca recalculando a disponibilidade e audita de/para', function () {
    $s = agendaScenario();
    $id = book($s['org'], $s, '09:00', [$s['corte']])->json('data.id');
    $other = book($s['org'], $s, '15:00', [$s['corte']])->json('data.id');

    $this->postJson(api($s['org'], "/appointments/{$id}/reschedule"), ['date' => '2027-03-01', 'time' => '15:00'])
        ->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');
    // Pode "remarcar" para um horário que se sobrepõe ao próprio horário atual.
    $this->postJson(api($s['org'], "/appointments/{$id}/reschedule"), ['date' => '2027-03-01', 'time' => '09:15'])
        ->assertOk()->assertJsonPath('data.time', '09:15');

    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'appointment.rescheduled')->firstOrFail());
    expect($log->old_values)->toBe(['starts_at' => '01/03/2027 09:00'])->and($log->new_values)->toBe(['starts_at' => '01/03/2027 09:15']);

    $this->travelTo(CarbonImmutable::parse('2027-03-01 15:10:00', 'America/Sao_Paulo'));
    $this->postJson(api($s['org'], "/appointments/{$other}/reschedule"), ['date' => '2027-03-01', 'time' => '16:00'])
        ->assertStatus(409)->assertJsonPath('error.code', 'cannot_reschedule');
});

it('cancela com motivo, libera o horário e não cancela depois do fim', function () {
    $s = agendaScenario();
    $id = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');

    $this->postJson(api($s['org'], "/appointments/{$id}/cancel"), [])->assertStatus(422);
    $this->postJson(api($s['org'], "/appointments/{$id}/cancel"), ['reason' => 'client_request'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.allowed_actions', []);
    book($s['org'], $s, '10:00', [$s['corte']])->assertCreated();
    $this->postJson(api($s['org'], "/appointments/{$id}/cancel"), ['reason' => 'shop'])->assertStatus(409);

    $late = book($s['org'], $s, '11:00', [$s['corte']])->json('data.id');
    $this->travelTo(CarbonImmutable::parse('2027-03-01 11:31:00', 'America/Sao_Paulo'));
    $this->postJson(api($s['org'], "/appointments/{$late}/cancel"), ['reason' => 'other'])
        ->assertStatus(409)->assertJsonPath('error.code', 'cannot_cancel');
});

it('agenda do dia posiciona expediente, pausa e agendamentos', function () {
    $s = agendaScenario();
    book($s['org'], $s, '09:00', [$s['barba']])->assertCreated();

    $day = $this->getJson(api($s['org'], '/agenda?date=2027-03-01'))->assertOk()->json('data');
    $col = $day['professionals'][0];
    expect($day['is_today'])->toBeTrue()
        ->and($day['now_min'])->toBe(480)
        ->and($day['range'])->toBe(['start_min' => 540, 'end_min' => 1140])
        ->and($day['allowed_actions'])->toBe(['create'])
        ->and($col['work'])->toBe([['start_min' => 540, 'end_min' => 1080]])
        ->and($col['breaks'])->toBe([['start_min' => 720, 'end_min' => 780]])
        ->and($col['appointments'][0])->toMatchArray(['start_min' => 540, 'end_min' => 560, 'blocked_until_min' => 570])
        ->and($col['appointments'][0]['appointment']['client']['phone_label'])->toBe('(27) 99999-8888');
});

it('agenda do dia mostra vários horários do mesmo profissional', function () {
    // Regressão: com dois ou mais horários do mesmo profissional, o carregamento preguiçoso derrubava a agenda (500).
    $s = agendaScenario();
    book($s['org'], $s, '09:00', [$s['barba']])->assertCreated();
    book($s['org'], $s, '10:00', [$s['corte']])->assertCreated();

    $col = $this->getJson(api($s['org'], '/agenda?date=2027-03-01'))->assertOk()->json('data.professionals.0');
    expect($col['appointments'])->toHaveCount(2)
        ->and($col['appointments'][1]['appointment']['professional']['name'])->toBe($col['name']);
});

it('profissional vê só a própria agenda, sem telefone, e não agenda', function () {
    $s = agendaScenario();
    $user = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $pedro, $s['unit']->id, [['09:00', '18:00']]);
    $mine = book($s['org'], $s, '09:00', [$s['corte']], ['professional_id' => $s['joao']])->json('data.id');
    $theirs = book($s['org'], $s, '09:00', [$s['corte']], ['professional_id' => $pedro])->json('data.id');

    $this->actingAs($user);
    $day = $this->getJson(api($s['org'], '/agenda'))->assertOk()->json('data');
    expect($day['scope'])->toBe('own')->and($day['professionals'])->toHaveCount(1)->and($day['allowed_actions'])->toBe([])
        ->and($day['professionals'][0]['appointments'][0]['appointment']['client'])->toMatchArray(['name' => 'Carlos Lima', 'phone_label' => null]);

    $this->getJson(api($s['org'], "/appointments/{$mine}"))->assertOk();
    $this->getJson(api($s['org'], "/appointments/{$theirs}"))->assertNotFound();
    book($s['org'], $s, '10:00', [$s['corte']])->assertForbidden();
    $this->getJson(api($s['org'], '/clients'))->assertForbidden();
});

it('consulta vê a agenda mas não agenda', function () {
    $s = agendaScenario();
    $viewer = makeMember($s['org'], SystemRole::Viewer);
    $this->actingAs($viewer)->getJson(api($s['org'], '/agenda'))->assertOk()->assertJsonPath('data.allowed_actions', []);
    $this->getJson(api($s['org'], '/availability?'.http_build_query(['unit_id' => $s['unit']->id, 'date' => '2027-03-01', 'service_ids' => [$s['corte']]])))->assertForbidden();
});
