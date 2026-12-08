<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;

/** Cenário da 1.18: João (09–18, pausa 12–13, corte e barba) e Pedro (09–18, só corte). */
function planScenario(): array
{
    $s = agendaScenario();
    $s['pedro'] = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $s['pedro'], $s['unit']->id, [['09:00', '18:00']]);

    return $s;
}

function board(array $s): array
{
    return test()->getJson(api($s['org'], '/queue?unit_id='.$s['unit']->id))->assertOk()->json('data');
}

function planOf(array $s, string $name): ?array
{
    return collect(board($s)['waiting'])->firstWhere('name', $name)['plan'] ?? null;
}

function act(array $s, string $visit, string $action): void
{
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => $action])->assertOk();
}

it('sem preferência vai para quem atende mais cedo e mostra com quem e quando (F11, F16)', function () {
    $s = planScenario();
    at('09:00');
    $ana = walkIn($s['org'], $s['unit']->id, 'Ana', $s['joao']);
    $id = callNext($s['org'], $s['unit']->id, $s['joao'])->json('data.id');
    expect($id)->toBe($ana);
    act($s, $ana, 'start');

    walkIn($s['org'], $s['unit']->id, 'Bia');
    expect(planOf($s, 'Bia'))->toMatchArray(['kind' => 'suggested', 'professional_name' => 'Pedro A.', 'wait_min' => 0, 'label' => 'Sem preferência → Pedro A. · agora']);

    walkIn($s['org'], $s['unit']->id, 'Caio');
    // Pedro ocupado com Bia até 09:30; João termina Ana às 09:30 também: empate → menos clientes planejados (João).
    expect(planOf($s, 'Caio'))->toMatchArray(['professional_name' => 'João S.', 'time' => '09:30', 'wait_min' => 30]);

    $pros = collect(board($s)['professionals'])->keyBy('name');
    expect($pros['João S.']['waiting_for'])->toBe(1)->and($pros['Pedro A.']['waiting_for'])->toBe(1)
        ->and($pros['Pedro A.']['free_label'])->toBe('Livre agora')
        ->and($pros['João S.']['free_label'])->toBe('Livre às ~09:30');
});

it('recalcula: se outro barbeiro fica livre antes, ele chama o cliente (F13)', function () {
    $s = planScenario();
    at('09:00');
    $a = walkIn($s['org'], $s['unit']->id, 'Ana', $s['joao']);
    $b = walkIn($s['org'], $s['unit']->id, 'Bruno', $s['pedro']);
    callNext($s['org'], $s['unit']->id, $s['joao']);
    callNext($s['org'], $s['unit']->id, $s['pedro']);
    act($s, $a, 'start');
    at('09:05');
    act($s, $b, 'start');
    walkIn($s['org'], $s['unit']->id, 'Caio');
    expect(planOf($s, 'Caio')['professional_name'])->toBe('João S.'); // João livre às 09:30, Pedro às 09:35

    at('09:12');
    act($s, $b, 'finish'); // Pedro terminou bem antes do previsto
    expect(planOf($s, 'Caio')['professional_name'])->toBe('Pedro A.');
    callNext($s['org'], $s['unit']->id, $s['pedro'])->assertOk()->assertJsonPath('data.name', 'Caio');
});

it('respeita o horário reservado de quem ainda não chegou (F9)', function () {
    $s = agendaScenario(); // só o João
    book($s['org'], $s, '09:30', [$s['corte']])->assertCreated();
    at('09:10');
    walkIn($s['org'], $s['unit']->id, 'Bia');

    // 09:10–09:40 bateria no agendamento das 09:30: vai para depois dele.
    expect(planOf($s, 'Bia'))->toMatchArray(['professional_name' => 'João S.', 'time' => '10:00']);
});

it('só planeja com quem faz os serviços do encaixe', function () {
    $s = planScenario();
    at('09:00');
    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'name' => 'Davi', 'service_ids' => [$s['barba']]])->assertCreated();

    expect(planOf($s, 'Davi')['professional_name'])->toBe('João S.'); // Pedro não faz barba
    callNext($s['org'], $s['unit']->id, $s['pedro'])->assertStatus(409)->assertJsonPath('error.code', 'queue_empty');
});

it('mostra a previsão antes de confirmar o encaixe (F16)', function () {
    $s = planScenario();
    at('09:00');
    $a = walkIn($s['org'], $s['unit']->id, 'Ana', $s['pedro']);
    callNext($s['org'], $s['unit']->id, $s['pedro']);
    act($s, $a, 'start');

    $q = fn (array $extra = []) => $this->getJson(api($s['org'], '/queue/preview?'.http_build_query(['unit_id' => $s['unit']->id, ...$extra])))->assertOk();
    $q()->assertJsonPath('data.professional_name', 'João S.')->assertJsonPath('data.sentence', 'Vai com João S., pode ser atendido agora.');
    $q(['professional_id' => $s['pedro']])->assertJsonPath('data.sentence', 'Com Pedro A., por volta das 09:30 (~30 min).');

    $this->actingAs(makeMember($s['org'], SystemRole::Professional));
    $q2 = $this->getJson(api($s['org'], '/queue/preview?unit_id='.$s['unit']->id))->assertForbidden();
});

it('fila da unidade encerrada: sem encaixe nem agendamento para hoje; agendados continuam (F1, F4)', function () {
    $s = planScenario();
    $appointment = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    at('09:00');
    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier);

    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id])->assertOk();
    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id])->assertOk(); // de novo: mesmo encerramento
    $b = board($s);
    expect($b['queue_closed']['label'])->toStartWith('Encerrada às 09:00 por')
        ->and($b['allowed_actions'])->toBe(['reopen_queue']);

    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'name' => 'Ana'])
        ->assertStatus(409)->assertJsonPath('error.code', 'queue_closed');
    $this->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated();

    $this->actingAs($s['owner']);
    $today = slotsFor($s['org'], $s['unit']->id, [$s['corte']]);
    expect(collect($today['professionals'])->pluck('reason')->unique()->all())->toBe(['queue_closed']);
    book($s['org'], $s, '15:00', [$s['corte']])->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');
    $tomorrow = slotsFor($s['org'], $s['unit']->id, [$s['corte']], null, '2027-03-08');
    expect(collect($tomorrow['professionals'])->pluck('reason')->all())->not->toContain('queue_closed');

    $this->actingAs($cashier);
    $this->postJson(api($s['org'], '/queue/reopen'), ['unit_id' => $s['unit']->id])->assertOk();
    walkIn($s['org'], $s['unit']->id, 'Ana');
    $this->postJson(api($s['org'], '/queue/reopen'), ['unit_id' => $s['unit']->id])->assertStatus(409)->assertJsonPath('error.code', 'queue_not_closed');

    $actions = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'like', 'queue.%')->pluck('action')->all());
    expect($actions)->toBe(['queue.closed', 'queue.reopened']);
});

it('encerramento vale só no dia (F5)', function () {
    $s = planScenario();
    at('17:00');
    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id])->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-03-08 09:00:00', 'America/Sao_Paulo'));
    expect(board($s)['queue_closed'])->toBeNull();
    walkIn($s['org'], $s['unit']->id, 'Ana');
});

it('o barbeiro encerra a própria fila; quem já é dele continua (F2, F15)', function () {
    $s = planScenario();
    $user = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$s['pedro']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();
    at('09:00');
    $mine = walkIn($s['org'], $s['unit']->id, 'Ana', $s['pedro']);

    $this->actingAs($user);
    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao']])->assertForbidden();
    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id])->assertForbidden();
    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['pedro']])->assertOk();

    $this->actingAs($s['owner']);
    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'name' => 'Bia', 'professional_id' => $s['pedro']])
        ->assertStatus(409)->assertJsonPath('error.code', 'professional_queue_closed');
    walkIn($s['org'], $s['unit']->id, 'Caio');
    expect(planOf($s, 'Caio')['professional_name'])->toBe('João S.');
    $pros = collect(board($s)['professionals'])->keyBy('name');
    expect($pros['Pedro A.']['queue_closed'])->not->toBeNull()->and($pros['Pedro A.']['allowed_actions'])->toBe(['reopen_queue']);

    $this->actingAs($user);
    callNext($s['org'], $s['unit']->id)->assertOk()->assertJsonPath('data.id', $mine);
    $this->actingAs($s['owner']);
    $slots = slotsFor($s['org'], $s['unit']->id, [$s['corte']], $s['pedro']);
    expect($slots['professionals'][0]['reason'])->toBe('queue_closed');
});

it('o dono que também atende encerra a própria fila pelo vínculo', function () {
    $s = planScenario();
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($s['owner'], $s['org'])->id])->assertOk();
    at('09:00');

    $mine = collect(board($s)['professionals'])->firstWhere('is_me', true);
    expect($mine['name'])->toBe('João S.')->and($mine['allowed_actions'])->toBe(['close_queue']);
    $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao']])->assertOk();
    walkIn($s['org'], $s['unit']->id, 'Bia');
    expect(planOf($s, 'Bia')['professional_name'])->toBe('Pedro A.');
});

it('sem nenhum barbeiro com fila aberta, o encaixe sem preferência é recusado (F3)', function () {
    $s = planScenario();
    at('09:00');
    foreach ([$s['joao'], $s['pedro']] as $p) {
        $this->postJson(api($s['org'], '/queue/close'), ['unit_id' => $s['unit']->id, 'professional_id' => $p])->assertOk();
    }
    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'name' => 'Ana'])
        ->assertStatus(409)->assertJsonPath('error.code', 'queue_closed');
});

it('fora do horário de todos, o cliente fica aguardando um barbeiro livre e qualquer um chama (F12)', function () {
    $s = planScenario();
    at('17:50');
    walkIn($s['org'], $s['unit']->id, 'Ana'); // 30 min não cabem até 18:00
    expect(planOf($s, 'Ana'))->toMatchArray(['kind' => 'unassigned', 'label' => 'Aguardando um barbeiro livre']);
    callNext($s['org'], $s['unit']->id, $s['pedro'])->assertOk()->assertJsonPath('data.name', 'Ana');
});
