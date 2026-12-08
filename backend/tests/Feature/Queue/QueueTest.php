<?php

use App\Domain\Access\SystemRole;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Visit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

it('check-in abre 2 h antes, é idempotente e só presentes entram na fila', function () {
    $s = agendaScenario(); // 08:00
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    $eleven = book($s['org'], $s, '11:00', [$s['corte']])->json('data.id');

    $this->getJson(api($s['org'], '/queue'))->assertJsonCount(0, 'data.waiting')->assertJsonCount(2, 'data.expected');

    $this->postJson(api($s['org'], "/appointments/{$eleven}/check-in"))->assertStatus(409)->assertJsonPath('error.code', 'too_early');
    $visit = $this->postJson(api($s['org'], "/appointments/{$ten}/check-in"))->assertCreated()->json('data.id');
    $this->postJson(api($s['org'], "/appointments/{$ten}/check-in"))->assertOk()->assertJsonPath('data.id', $visit);

    $board = $this->getJson(api($s['org'], '/queue'))->json('data');
    expect($board['waiting'])->toHaveCount(1)->and($board['waiting'][0]['position'])->toBe(1)
        ->and($board['expected'])->toHaveCount(1);
    $this->getJson(api($s['org'], "/appointments/{$ten}"))->assertJsonPath('data.presence.label', 'Presente');
});

it('agendado que não chegou não trava: o encaixe presente é chamado', function () {
    $s = agendaScenario();
    at('09:00');
    book($s['org'], $s, '09:00', [$s['corte']])->assertCreated(); // não fez check-in
    $marcos = walkIn($s['org'], $s['unit']->id, 'Marcos Paulo');

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()
        ->assertJsonPath('data.id', $marcos)->assertJsonPath('data.status', 'called')->assertJsonPath('data.public_name', 'Marcos P.');
});

it('com prioridade a partir do horário: agendados cujo horário chegou antes dos demais, depois por chegada (1.18b, from_start)', function () {
    $s = agendaScenario();
    $this->patchJson(api($s['org'], "/units/{$s['unit']->id}"), ['appointment_priority' => 'from_start'])->assertOk();
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    $noon = book($s['org'], $s, '13:00', [$s['corte']])->json('data.id');
    at('09:00');
    $early = walkIn($s['org'], $s['unit']->id, 'Primeiro');
    at('09:30');
    $this->postJson(api($s['org'], "/appointments/{$ten}/check-in"))->assertCreated();
    at('09:40');
    $late = walkIn($s['org'], $s['unit']->id, 'Terceiro');
    at('11:10');
    $this->postJson(api($s['org'], "/appointments/{$noon}/check-in"))->assertCreated();

    at('09:58');
    $names = collect($this->getJson(api($s['org'], '/queue'))->json('data.waiting'))->pluck('name')->all();
    // 10:00 já "chegou" (margem de 5 min); os outros por ordem de chegada.
    expect($names[0])->toBe('Carlos Lima')->and(array_slice($names, 1, 2))->toBe(['Primeiro', 'Terceiro']);
});

it('dois profissionais nunca chamam a mesma pessoa e a preferência é respeitada', function () {
    $s = agendaScenario();
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    at('09:00');
    $forJoao = walkIn($s['org'], $s['unit']->id, 'Quer o João', $s['joao']);
    $any = walkIn($s['org'], $s['unit']->id, 'Qualquer um');

    $a = callNext($s['org'], $s['unit']->id, $pedro)->assertOk()->json('data.id');
    $b = callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->json('data.id');
    expect($a)->toBe($any)->and($b)->toBe($forJoao);

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertStatus(409)->assertJsonPath('error.code', 'already_calling');
});

it('repetir a chamada com o mesmo request_id devolve a mesma pessoa', function () {
    $s = agendaScenario();
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    walkIn($s['org'], $s['unit']->id, 'Bia');
    $rid = (string) Str::uuid7();
    $first = callNext($s['org'], $s['unit']->id, $s['joao'], $rid)->json('data.id');
    callNext($s['org'], $s['unit']->id, $s['joao'], $rid)->assertOk()->assertJsonPath('data.id', $first);
    expect(collect($this->getJson(api($s['org'], '/queue'))->json('data.waiting'))->pluck('name')->all())->toBe(['Bia']);
});

it('rechama até 3 vezes, marca ausente, volta para a fila e finaliza', function () {
    $s = agendaScenario();
    $appointment = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    at('09:50');
    $this->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated();
    $id = callNext($s['org'], $s['unit']->id, $s['joao'])->json('data.id');
    $go = fn (string $action) => $this->postJson(api($s['org'], "/visits/{$id}/transition"), ['action' => $action]);

    $go('recall')->assertOk()->assertJsonPath('data.call_count', 2);
    expect($go('recall')->assertOk()->assertJsonPath('data.call_count', 3)->json('data.allowed_actions'))->not->toContain('recall');
    $go('recall')->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    $go('missed')->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.second_call', true); // N4
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertJsonPath('data.id', $id);
    $go('missed')->assertOk()->assertJsonPath('data.status', 'missed'); // N5
    $go('requeue')->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.second_call', false);

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertJsonPath('data.id', $id);
    $go('finish')->assertStatus(409);
    $go('start')->assertOk()->assertJsonPath('data.status', 'in_service');
    $go('finish')->assertOk()->assertJsonPath('data.status', 'done');
    expect(inOrg($s['org'], fn () => Appointment::query()->find($appointment)->status))->toBe('completed');
});

it('não compareceu só depois da tolerância e libera o horário', function () {
    $s = agendaScenario();
    $id = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    at('10:10');
    $this->postJson(api($s['org'], "/appointments/{$id}/no-show"))->assertStatus(409)->assertJsonPath('error.code', 'too_early_for_no_show');
    at('10:16');
    $this->postJson(api($s['org'], "/appointments/{$id}/no-show"))->assertOk()->assertJsonPath('data.status', 'no_show');
    $this->postJson(api($s['org'], "/appointments/{$id}/check-in"))->assertStatus(409)->assertJsonPath('error.code', 'appointment_not_scheduled');
});

it('profissional chama só para si e recepção não chama', function () {
    $s = agendaScenario();
    $user = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    walkIn($s['org'], $s['unit']->id, 'Bia');

    $this->actingAs($user);
    callNext($s['org'], $s['unit']->id, $pedro)->assertForbidden();
    callNext($s['org'], $s['unit']->id)->assertOk()->assertJsonPath('data.professional.name', 'João S.');
    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'name' => 'X'])->assertForbidden();

    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    callNext($s['org'], $s['unit']->id, $pedro)->assertForbidden();
});

it('audita check-in e chamada', function () {
    $s = agendaScenario();
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk();
    $actions = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'like', 'visit.%')->pluck('action')->all());
    expect($actions)->toContain('visit.walk_in', 'visit.called');
});

it('o banco impede um profissional com duas pessoas chamadas ao mesmo tempo', function () {
    $s = agendaScenario();
    at('09:00');
    $a = walkIn($s['org'], $s['unit']->id, 'Ana');
    $b = walkIn($s['org'], $s['unit']->id, 'Bia');
    inOrg($s['org'], function () use ($a, $b, $s) {
        Visit::query()->whereKey($a)->update(['status' => 'called', 'professional_id' => $s['joao']]);
        Visit::query()->whereKey($b)->update(['status' => 'called', 'professional_id' => $s['joao']]);
    });
})->throws(QueryException::class);
