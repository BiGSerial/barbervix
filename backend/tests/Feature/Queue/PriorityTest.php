<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Unit;

/** Cliente extra no cenário da agenda (o cenário traz só o Carlos). */
function otherClient(array $s, string $name, string $phone): string
{
    return test()->postJson(api($s['org'], '/clients'), ['name' => $name, 'phone' => $phone])->assertCreated()->json('data.id');
}

function checkIn(array $s, string $appointment): string
{
    return test()->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated()->json('data.id');
}

function waitingNames(array $s): array
{
    return collect(board($s)['waiting'])->pluck('name')->all();
}

function setUnit(array $s, array $data): void
{
    test()->patchJson(api($s['org'], "/units/{$s['unit']->id}"), ['name' => $s['unit']->name, 'timezone' => 'America/Sao_Paulo', ...$data])->assertOk();
}

it('agendado no prazo passa à frente de encaixe que chegou antes; fora do prazo vai para o fim (R1, R2)', function () {
    $s = agendaScenario();
    $diego = otherClient($s, 'Diego Reis', '(27) 98888-1111');
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->assertCreated()->json('data.id');
    $tenThirty = book($s['org'], $s, '10:30', [$s['corte']], ['client_id' => $diego])->assertCreated()->json('data.id');

    at('09:20');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    at('09:40');
    checkIn($s, $ten); // prazo: 09:45
    at('10:20');
    checkIn($s, $tenThirty); // prazo: 10:15 → perdeu a prioridade

    $rows = collect(board($s)['waiting'])->keyBy('name');
    expect(waitingNames($s))->toBe(['Carlos Lima', 'Ana', 'Diego Reis'])
        ->and($rows['Carlos Lima']['priority'])->toBeTrue()
        ->and($rows['Carlos Lima']['priority_label'])->toBe('Prioridade do agendamento')
        ->and($rows['Diego Reis']['priority'])->toBeFalse()
        ->and($rows['Diego Reis']['priority_label'])->toBe('Chegou depois do prazo · fim da fila');

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.name', 'Carlos Lima');
});

it('agendado presente cedo é atendido antes do horário se o barbeiro está livre (R3)', function () {
    $s = agendaScenario();
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->assertCreated()->json('data.id');
    at('09:15');
    checkIn($s, $ten);
    walkIn($s['org'], $s['unit']->id, 'Ana');

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.name', 'Carlos Lima');
});

it('encaixe ocupa o horário de quem passou do prazo sem chegar (R3, R4)', function () {
    $s = agendaScenario();
    book($s['org'], $s, '09:30', [$s['corte']])->assertCreated();
    at('09:10');
    walkIn($s['org'], $s['unit']->id, 'Bia');
    // Dentro do prazo: o horário das 09:30 fica reservado.
    expect(planOf($s, 'Bia'))->toMatchArray(['time' => '10:00']);

    at('09:16'); // prazo do das 09:30 acabou às 09:15
    expect(planOf($s, 'Bia'))->toMatchArray(['time' => '09:16', 'wait_min' => 0]);
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.name', 'Bia');
});

it('a partir do horário marcado: antes dele o agendado espera pela chegada (from_start)', function () {
    $s = agendaScenario();
    setUnit($s, ['appointment_priority' => 'from_start', 'checkin_deadline_min' => 10]);
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->assertCreated()->json('data.id');
    at('09:20');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    at('09:30');
    checkIn($s, $ten);
    expect(waitingNames($s))->toBe(['Ana', 'Carlos Lima']);

    at('09:56'); // margem de 5 min do horário
    expect(waitingNames($s))->toBe(['Carlos Lima', 'Ana']);
});

it('prazo depois do horário: check-in 8 min atrasado ainda tem prioridade com prazo de +10', function () {
    $s = agendaScenario();
    setUnit($s, ['checkin_deadline_min' => 10]);
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->assertCreated()->json('data.id');
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    at('10:08');
    checkIn($s, $ten);
    expect(waitingNames($s))->toBe(['Carlos Lima', 'Ana']);
});

it('valida a configuração da unidade', function () {
    $s = agendaScenario();
    test()->patchJson(api($s['org'], "/units/{$s['unit']->id}"), ['name' => 'X Centro', 'timezone' => 'America/Sao_Paulo', 'checkin_deadline_min' => 45, 'appointment_priority' => 'sempre'])
        ->assertUnprocessable()->assertJsonValidationErrors(['checkin_deadline_min', 'appointment_priority'], 'error.fields');
    expect(inOrg($s['org'], fn () => Unit::query()->find($s['unit']->id)->checkin_deadline_min))->toBe(-15);
});

it('remaneja: muda de barbeiro, dá e tira a prioridade, com auditoria (R7–R10)', function () {
    $s = planScenario();
    at('09:00');
    $ana = walkIn($s['org'], $s['unit']->id, 'Ana', $s['joao']);
    $bia = walkIn($s['org'], $s['unit']->id, 'Bia', $s['joao']);
    expect(collect(board($s)['waiting'])->firstWhere('name', 'Bia')['allowed_actions'])->toContain('reassign');

    test()->postJson(api($s['org'], "/visits/{$bia}/reassign"), ['professional_id' => $s['pedro'], 'priority' => true])->assertOk()
        ->assertJsonPath('data.preferred_professional.name', 'Pedro A.')
        ->assertJsonPath('data.priority', true)
        ->assertJsonPath('data.priority_label', 'Prioridade dada pela recepção');
    expect(waitingNames($s))->toBe(['Bia', 'Ana']);

    test()->postJson(api($s['org'], "/visits/{$bia}/reassign"), ['professional_id' => null, 'priority' => false])->assertOk()
        ->assertJsonPath('data.preferred_professional', null)->assertJsonPath('data.priority', false);
    expect(waitingNames($s))->toBe(['Ana', 'Bia']);

    $logs = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'visit.reassigned')->orderBy('id')->get());
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->old_values)->toEqual(['professional' => 'João S.', 'priority' => 'Não'])
        ->and($logs[0]->new_values)->toEqual(['professional' => 'Pedro A.', 'priority' => 'Sim']);

    // Chamado não se remaneja; fila encerrada do destino é recusada.
    callNext($s['org'], $s['unit']->id, $s['joao']);
    test()->postJson(api($s['org'], "/visits/{$ana}/reassign"), ['professional_id' => null, 'priority' => true])
        ->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
    test()->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['pedro']])->assertOk();
    test()->postJson(api($s['org'], "/visits/{$bia}/reassign"), ['professional_id' => $s['pedro'], 'priority' => false])
        ->assertStatus(409)->assertJsonPath('error.code', 'professional_queue_closed');
});

it('agendado remanejado sem prioridade e depois com prioridade volta ao horário marcado (R9)', function () {
    $s = agendaScenario();
    $ten = book($s['org'], $s, '10:00', [$s['corte']])->assertCreated()->json('data.id');
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Ana');
    at('10:20');
    $visit = checkIn($s, $ten); // fora do prazo
    expect(waitingNames($s))->toBe(['Ana', 'Carlos Lima']);

    test()->postJson(api($s['org'], "/visits/{$visit}/reassign"), ['professional_id' => $s['joao'], 'priority' => true])->assertOk()
        ->assertJsonPath('data.priority_label', 'Prioridade do agendamento');
    expect(waitingNames($s))->toBe(['Carlos Lima', 'Ana']);
});

it('barbeiro não remaneja; outra organização não vê a passagem', function () {
    $s = agendaScenario();
    at('09:00');
    $ana = walkIn($s['org'], $s['unit']->id, 'Ana');
    $this->actingAs(makeMember($s['org'], SystemRole::Professional));
    test()->postJson(api($s['org'], "/visits/{$ana}/reassign"), ['professional_id' => null, 'priority' => true])
        ->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');

    ['org' => $other, 'owner' => $otherOwner] = makeOrganization();
    $this->actingAs($otherOwner);
    test()->postJson(api($other, "/visits/{$ana}/reassign"), ['professional_id' => null, 'priority' => true])->assertNotFound();
});
