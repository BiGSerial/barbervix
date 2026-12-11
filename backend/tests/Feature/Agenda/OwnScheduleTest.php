<?php

use App\Domain\Access\SystemRole;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\TimeOffRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** João ligado a um acesso de profissional; devolve o usuário dele. */
function barberJoao(array $s): User
{
    $user = makeMember($s['org'], SystemRole::Professional);
    test()->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();
    test()->actingAs($user);

    return $user;
}

/** Horários livres do João no dia, como "HH:MM". */
function joaoSlots(array $s, string $date = '2027-03-01'): array
{
    return collect(slotsFor($s['org'], $s['unit']->id, [$s['corte']], $s['joao'], $date)['professionals'])->firstWhere('id', $s['joao'])['slots'] ?? [];
}

function mine(array $s): array
{
    return test()->getJson(api($s['org'], '/me/schedule?unit_id='.$s['unit']->id))->assertOk()->json('data');
}

it('mostra os próximos dias do próprio barbeiro e exige o vínculo (H1)', function () {
    $s = agendaScenario();
    $this->actingAs(makeMember($s['org'], SystemRole::Professional));
    $this->getJson(api($s['org'], '/me/schedule'))->assertForbidden()->assertJsonPath('error.code', 'no_professional');

    $barber = barberJoao($s);
    $data = mine($s);
    expect($data['professional']['name'])->toBe('João S.')
        ->and($data['days'])->toHaveCount(14)
        ->and($data['days'][0]['label'])->toBe('Hoje')
        ->and($data['days'][0]['work'])->toBe(['09:00–12:00', '13:00–18:00'])
        ->and($data['allowed_actions'])->toContain('close_day');
});

it('bloqueia um horário, some da agenda e só remove os próprios (H3–H5)', function () {
    $s = agendaScenario();
    $barber = barberJoao($s);
    $this->postJson(api($s['org'], '/me/schedule/blocks'), ['unit_id' => $s['unit']->id, 'date' => '2027-03-01', 'start' => '10:00', 'end' => '11:00', 'note' => 'Dentista'])
        ->assertCreated();
    $this->actingAs($s['owner']);
    expect(joaoSlots($s))->not->toContain('10:00')->not->toContain('10:30');

    // Bloqueio da gerência não é removível pelo barbeiro.
    $staff = $this->postJson(api($s['org'], '/time-blocks'), ['kind' => 'block', 'all_day' => false, 'professional_id' => $s['joao'], 'starts_at' => '2027-03-01T15:00', 'ends_at' => '2027-03-01T16:00'])
        ->assertCreated()->json('data.id');
    $this->actingAs($barber);
    $blocks = collect(mine($s)['days'][0]['blocks']);
    $own = $blocks->firstWhere('removable', true);
    expect($own['label'])->toBe('10:00–11:00')->and($own['note'])->toBe('Dentista')
        ->and($blocks->firstWhere('id', $staff)['removable'])->toBeFalse();
    $this->deleteJson(api($s['org'], "/me/schedule/blocks/{$staff}"))->assertNotFound();
    $this->deleteJson(api($s['org'], "/me/schedule/blocks/{$own['id']}"))->assertNoContent();
});

it('não bloqueia por cima de cliente agendado (H4)', function () {
    $s = agendaScenario();
    book($s['org'], $s, '10:00', [$s['corte']])->assertCreated();
    $barber = barberJoao($s);
    $this->postJson(api($s['org'], '/me/schedule/blocks'), ['unit_id' => $s['unit']->id, 'date' => '2027-03-01', 'start' => '09:30', 'end' => '11:00'])
        ->assertStatus(409)->assertJsonPath('error.code', 'has_appointments')
        ->assertJsonPath('error.message', 'Há 1 cliente agendado nesse período (10:00). Remarque com a recepção antes.');
    $this->postJson(api($s['org'], '/me/schedule/blocks'), ['unit_id' => $s['unit']->id, 'date' => '2027-02-28', 'start' => '09:30', 'end' => '11:00'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'past_period');
});

it('encerra o dia: agendados continuam, sem novos horários, fila encerrada; e reabre (H6–H7)', function () {
    $s = agendaScenario();
    book($s['org'], $s, '15:00', [$s['corte']])->assertCreated();
    $barber = barberJoao($s);
    at('11:00');
    $this->postJson(api($s['org'], '/me/schedule/close-day'), ['unit_id' => $s['unit']->id])->assertOk()->assertJsonPath('data.day_closed', true);
    $this->postJson(api($s['org'], '/me/schedule/close-day'), ['unit_id' => $s['unit']->id])->assertOk(); // idempotente

    $this->actingAs($s['owner']);
    expect(joaoSlots($s))->toBe([]);
    $joao = collect(board($s)['professionals'])->firstWhere('id', $s['joao']);
    expect($joao['queue_closed'])->not->toBeNull();
    expect(inOrg($s['org'], fn () => Appointment::query()->where('status', 'scheduled')->count()))->toBe(1); // o agendado continua

    $this->actingAs($barber);
    $this->postJson(api($s['org'], '/me/schedule/reopen-day'), ['unit_id' => $s['unit']->id])->assertOk()->assertJsonPath('data.day_closed', false);
    $this->postJson(api($s['org'], '/me/schedule/reopen-day'), ['unit_id' => $s['unit']->id])->assertStatus(409)->assertJsonPath('error.code', 'day_not_closed');
    $this->actingAs($s['owner']);
    expect(joaoSlots($s))->toContain('16:00');
});

it('abre horário extra dentro do funcionamento, sem sobrepor o expediente (H8–H11)', function () {
    $s = agendaScenario();
    $barber = barberJoao($s);
    $extra = fn (string $start, string $end, string $date = '2027-03-01') => $this->postJson(api($s['org'], '/me/schedule/extra-hours'), ['unit_id' => $s['unit']->id, 'date' => $date, 'start' => $start, 'end' => $end]);

    $extra('07:00', '09:00')->assertUnprocessable()->assertJsonPath('error.code', 'outside_unit_hours');
    $extra('17:00', '18:30')->assertUnprocessable()->assertJsonPath('error.code', 'overlaps_work');
    $extra('10:00', '11:00', '2027-03-02')->assertUnprocessable()->assertJsonPath('error.code', 'outside_unit_hours'); // terça: unidade fechada
    $extra('18:00', '19:00')->assertCreated();
    $extra('18:30', '19:00')->assertUnprocessable()->assertJsonPath('error.code', 'overlaps_extra');

    $this->actingAs($s['owner']);
    expect(joaoSlots($s))->toContain('18:00')->toContain('18:30');
    book($s['org'], $s, '18:30', [$s['corte']])->assertCreated();

    $this->actingAs($barber);
    $id = mine($s)['days'][0]['extras'][0]['id'];
    $this->deleteJson(api($s['org'], "/me/schedule/extra-hours/{$id}"))->assertStatus(409)->assertJsonPath('error.code', 'has_appointments');
});

it('pede folga, a gerência aprova e a agenda fecha o dia; observação fora da auditoria (H12–H13, H17)', function () {
    $s = agendaScenario();
    $barber = barberJoao($s);
    $id = $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'day_off', 'start_date' => '2027-03-08', 'end_date' => '2027-03-08', 'note' => 'Exame médico'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'vacation', 'start_date' => '2027-03-07', 'end_date' => '2027-03-10'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'overlaps_request');
    // A observação fica cifrada no banco.
    expect(DB::table('time_off_requests')->where('id', $id)->value('note'))->not->toContain('Exame');

    $this->getJson(api($s['org'], '/time-off-requests'))->assertForbidden();
    $this->postJson(api($s['org'], "/time-off-requests/{$id}/approve"))->assertForbidden();

    $this->actingAs($s['owner']);
    $list = $this->getJson(api($s['org'], '/time-off-requests'))->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['note'])->toBe('Exame médico')->and($list[0]['professional']['name'])->toBe('João S.');
    expect(collect($this->getJson(api($s['org'], '/home'))->json('data.stats'))->firstWhere('key', 'time_off_pending')['value'])->toBe(1);

    $this->postJson(api($s['org'], "/time-off-requests/{$id}/approve"))->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson(api($s['org'], "/time-off-requests/{$id}/reject"))->assertStatus(409)->assertJsonPath('error.code', 'request_not_pending');
    expect(joaoSlots($s, '2027-03-08'))->toBe([]);

    $logs = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'like', 'time_off.%')->get());
    // mesmo instante congelado: a ordem entre os dois registros não é garantida
    expect($logs->pluck('action')->all())->toEqualCanonicalizing(['time_off.requested', 'time_off.approved'])
        ->and(json_encode($logs->pluck('new_values')))->not->toContain('Exame');
});

it('aprovar com cliente agendado no período é recusado; recusar guarda o motivo; cancelar só pendente (H13, H15)', function () {
    $s = agendaScenario();
    book($s['org'], $s, '10:00', [$s['corte']], ['date' => '2027-03-08'])->assertCreated();
    $user = barberJoao($s);
    $a = $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'day_off', 'start_date' => '2027-03-08', 'end_date' => '2027-03-08'])->json('data.id');
    $b = $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'day_off', 'start_date' => '2027-03-15', 'end_date' => '2027-03-15'])->json('data.id');
    $c = $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'day_off', 'start_date' => '2027-03-22', 'end_date' => '2027-03-22'])->json('data.id');

    $this->actingAs($s['owner']);
    expect(collect($this->getJson(api($s['org'], '/time-off-requests'))->json('data'))->firstWhere('id', $a)['appointments_in_period'])->toBe(1);
    $this->postJson(api($s['org'], "/time-off-requests/{$a}/approve"))->assertStatus(409)->assertJsonPath('error.code', 'has_appointments');
    $this->postJson(api($s['org'], "/time-off-requests/{$b}/reject"), ['note' => 'Semana de movimento'])->assertOk()
        ->assertJsonPath('data.decision_note', 'Semana de movimento');

    $this->actingAs($user);
    $this->postJson(api($s['org'], "/me/schedule/time-off/{$b}/cancel"))->assertStatus(409);
    $this->postJson(api($s['org'], "/me/schedule/time-off/{$c}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');
    $statuses = collect(mine($s)['requests'])->pluck('status', 'id');
    expect($statuses[$b])->toBe('rejected');
});

it('o dono que também atende tem a folga aprovada na hora (H14)', function () {
    $s = agendaScenario();
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($s['owner'], $s['org'])->id])->assertOk();
    $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'vacation', 'start_date' => '2027-03-08', 'end_date' => '2027-03-12'])
        ->assertCreated()->assertJsonPath('data.status', 'approved');
    expect(inOrg($s['org'], fn () => TimeOffRequest::query()->first()->time_block_id))->not->toBeNull();
    expect(joaoSlots($s, '2027-03-08'))->toBe([]);
});

it('ninguém mexe no horário de outra pessoa: o profissional vem sempre do vínculo', function () {
    $s = agendaScenario();
    $barber = barberJoao($s);
    $this->postJson(api($s['org'], '/me/schedule/blocks'), ['unit_id' => $s['unit']->id, 'date' => '2027-03-01', 'start' => '10:00', 'end' => '11:00'])->assertCreated();
    $blockId = collect(mine($s)['days'][0]['blocks'])->first()['id'];

    $this->actingAs($s['owner']);
    $pedro = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]);
    $other = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$pedro}"), ['membership_id' => membershipOf($other, $s['org'])->id])->assertOk();
    $this->actingAs($other);
    $this->deleteJson(api($s['org'], "/me/schedule/blocks/{$blockId}"))->assertNotFound();
    expect(mine($s)['professional']['name'])->toBe('Pedro A.');

    ['org' => $otherOrg, 'owner' => $otherOwner] = makeOrganization();
    $this->actingAs($otherOwner);
    $this->postJson(api($otherOrg, "/time-off-requests/{$blockId}/approve"))->assertNotFound();
});

it('apaga pedidos encerrados 1 ano após o fim, mantendo os pendentes (T26)', function () {
    $s = agendaScenario();
    $user = barberJoao($s);
    $old = $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'day_off', 'start_date' => '2027-03-08', 'end_date' => '2027-03-08'])->json('data.id');
    $pending = $this->postJson(api($s['org'], '/me/schedule/time-off'), ['kind' => 'day_off', 'start_date' => '2027-03-15', 'end_date' => '2027-03-15'])->json('data.id');
    $this->postJson(api($s['org'], "/me/schedule/time-off/{$old}/cancel"))->assertOk();

    $this->travelTo(now()->addYear()->addDays(10));
    $this->artisan('barbervix:prune-time-off')->assertSuccessful();
    expect(DB::table('time_off_requests')->pluck('id')->all())->toBe([$pending]);
});
