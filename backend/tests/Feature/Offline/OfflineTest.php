<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\OfflineEvent;
use App\Models\Visit;
use Illuminate\Support\Str;

/** Atendimento completo offline: encaixe → chamar → iniciar → serviço → finalizar → pagar. */
function offlineFlow(array $s, array $o, int $paid = 4500): array
{
    $d = $o['device'];
    $visit = (string) Str::uuid7();
    $op = $o['operator'];

    return [$visit, [
        $d->event('walk_in', ['visit_id' => $visit, 'name' => 'Pedro Alves'], $op, '09:00'),
        $d->event('call', ['visit_id' => $visit, 'professional_id' => $s['joao']], $op, '09:05'),
        $d->event('transition', ['visit_id' => $visit, 'action' => 'start'], $op, '09:10'),
        $d->event('add_item', ['visit_id' => $visit, 'item_id' => (string) Str::uuid7(), 'service_id' => $s['corte']], $op, '09:11'),
        $d->event('transition', ['visit_id' => $visit, 'action' => 'finish'], $op, '09:40'),
        $d->event('pay', ['visit_id' => $visit, 'request_id' => (string) Str::uuid7(), 'parts' => [['method_id' => methods($s)['pix'], 'amount_cents' => $paid]]], $op, '09:41'),
    ]];
}

it('diário íntegro é reaplicado pelas regras online, na hora estimada, e a repetição não duplica', function () {
    $s = agendaScenario();
    $o = offlineSetup($s);
    expect($o['grant']['snapshot']['services'])->toHaveCount(2)
        ->and(json_encode($o['grant']['snapshot']))->not->toContain('99999');
    openCash($s);
    [$visit, $events] = offlineFlow($s, $o);
    at('10:00');
    $res = syncEvents($s, $o['id'], $events)->assertOk()->json('data');
    expect($res['counts'])->toMatchArray(['applied' => 6, 'rejected' => 0, 'flagged' => 0]);

    $v = inOrg($s['org'], fn () => Visit::query()->with('tab')->find($visit));
    expect($v->status)->toBe('done')
        ->and($v->started_at->setTimezone('America/Sao_Paulo')->format('H:i'))->toBe('09:10')
        ->and($v->tab->status)->toBe('paid');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'tab.paid')->value('offline_event_id')))->not->toBeNull();

    $again = syncEvents($s, $o['id'], $events)->assertOk()->json('data');
    expect($again['counts'])->toMatchArray(['applied' => 0, 'repeated' => 6]);
});

it('corpo alterado, lacuna na sequência ou assinatura de outra chave bloqueiam o aparelho', function () {
    $s = agendaScenario();
    $o = offlineSetup($s);
    [, $events] = offlineFlow($s, $o);
    $tampered = $events;
    $tampered[0]['body'] = str_replace('Pedro Alves', 'Outro Nome', $tampered[0]['body']);
    at('10:00');
    syncEvents($s, $o['id'], $tampered)->assertStatus(409)->assertJsonPath('error.code', 'integrity_failed');
    syncEvents($s, $o['id'], $events)->assertStatus(409)->assertJsonPath('error.code', 'device_blocked');

    // Novo aparelho: lacuna na sequência.
    $o2 = offlineSetup($s);
    [, $events2] = offlineFlow($s, $o2);
    syncEvents($s, $o2['id'], [$events2[0], $events2[2]])->assertStatus(409)->assertJsonPath('error.code', 'integrity_failed');
    expect(inOrg($s['org'], fn () => OfflineEvent::query()->where('device_id', $o2['id'])->count()))->toBe(1);

    // Outra chave assinando.
    $o3 = offlineSetup($s);
    $intruder = new FakeOfflineDevice;
    $intruder->grant = $o3['device']->grant;
    syncEvents($s, $o3['id'], [$intruder->event('walk_in', ['visit_id' => (string) Str::uuid7(), 'name' => 'X Y'], $o3['operator'], '09:00')])
        ->assertStatus(409)->assertJsonPath('error.code', 'integrity_failed');
});

it('recusa e manda para revisão: operador fora da autorização, teto, total divergente, autorização vencida; caixa só fecha após revisão', function () {
    $s = agendaScenario();
    offlineSetup($s);
    $session = openCash($s);
    $stranger = membershipOf(makeMember($s['org'], SystemRole::Cashier), $s['org'])->id;
    // Segundo cadastro revoga o primeiro (O1).
    $o2 = offlineSetup($s);
    $d = $o2['device'];
    $op = $o2['operator'];
    $v = (string) Str::uuid7();
    $methods = methods($s);
    $chain = [
        $d->event('walk_in', ['visit_id' => $v, 'name' => 'Pedro Alves'], $op, '09:00'),
        $d->event('walk_in', ['visit_id' => (string) Str::uuid7(), 'name' => 'Sem Pin'], $stranger, '09:02'),
        $d->event('call', ['visit_id' => $v, 'professional_id' => $s['joao']], $op, '09:05'),
        $d->event('transition', ['visit_id' => $v, 'action' => 'start'], $op, '09:10'),
        $d->event('add_item', ['visit_id' => $v, 'item_id' => (string) Str::uuid7(), 'service_id' => $s['corte']], $op, '09:11'),
        $d->event('transition', ['visit_id' => $v, 'action' => 'finish'], $op, '09:40'),
        $d->event('pay', ['visit_id' => $v, 'request_id' => (string) Str::uuid7(), 'parts' => [['method_id' => $methods['pix'], 'amount_cents' => 60000]]], $op, '09:41'),
        $d->event('pay', ['visit_id' => $v, 'request_id' => (string) Str::uuid7(), 'parts' => [['method_id' => $methods['pix'], 'amount_cents' => 4000]]], $op, '09:42'),
        $d->event('walk_in', ['visit_id' => (string) Str::uuid7(), 'name' => 'Muito Tarde'], $op, '17:30'),
    ];
    at('18:00');
    $res = syncEvents($s, $o2['id'], $chain)->assertOk()->json('data');
    expect(array_column($res['results'], 'code'))->toBe([null, 'operator_not_authorized', null, null, null, null, 'offline_limit', 'amount_mismatch', 'grant_expired'])
        ->and($res['counts'])->toMatchArray(['applied' => 5, 'rejected' => 4]);

    $close = fn () => $this->postJson(api($s['org'], "/cash-sessions/{$session}/close"), ['request_id' => (string) Str::uuid7(), 'counts' => collect($this->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))->map(fn ($r) => ['method_id' => $r['method_id'], 'informed_cents' => $r['expected_cents']])->values()->all()]);
    $close()->assertStatus(409)->assertJsonPath('error.code', 'offline_review_pending');

    $review = $this->getJson(api($s['org'], '/offline'))->assertOk()->json('data.review');
    expect($review)->toHaveCount(4);
    $reception = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($reception)->postJson(api($s['org'], "/offline/events/{$review[0]['id']}/resolve"), ['note' => 'Conferido'])->assertForbidden();
    $this->actingAs($s['owner']);
    foreach ($review as $item) {
        $this->postJson(api($s['org'], "/offline/events/{$item['id']}/resolve"), ['note' => 'Conferido com a recepção'])->assertOk();
    }
    $close()->assertOk();
});

it('hora do aparelho que volta gera alerta, mas o fato é aplicado', function () {
    $s = agendaScenario();
    $o = offlineSetup($s);
    $d = $o['device'];
    $events = [
        $d->event('walk_in', ['visit_id' => (string) Str::uuid7(), 'name' => 'Ana Lima'], $o['operator'], '09:30'),
        $d->event('walk_in', ['visit_id' => (string) Str::uuid7(), 'name' => 'Bia Reis'], $o['operator'], '09:00'),
    ];
    at('10:00');
    $res = syncEvents($s, $o['id'], $events)->assertOk()->json('data');
    expect($res['counts'])->toMatchArray(['applied' => 2, 'flagged' => 1])->and($res['results'][1]['flagged'])->toBeTrue();
});

it('PIN fraco é recusado; só a gerência cadastra aparelho; recepção emite autorização', function () {
    $s = agendaScenario();
    $this->putJson(api($s['org'], '/offline/pin'), ['pin' => '1234'])->assertStatus(422)->assertJsonPath('error.code', 'weak_pin');
    $this->putJson(api($s['org'], '/offline/pin'), ['pin' => '0000'])->assertStatus(422);
    $this->putJson(api($s['org'], '/offline/pin'), ['pin' => '12ab'])->assertStatus(422);
    $o = offlineSetup($s);
    $reception = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($reception)->postJson(api($s['org'], '/offline/devices'), ['unit_id' => $s['unit']->id, 'name' => 'X', 'public_key' => (new FakeOfflineDevice)->spki])->assertForbidden();
    $this->actingAs($reception)->putJson(api($s['org'], '/offline/pin'), ['pin' => '2468'])->assertOk();
    $grant = $this->actingAs($reception)->postJson(api($s['org'], "/offline/devices/{$o['id']}/grant"), ['device_time_ms' => (int) now()->getTimestampMs()])->assertOk()->json('data');
    expect(collect($grant['operators'])->pluck('name')->all())->toHaveCount(2);
    $this->actingAs(makeMember($s['org'], SystemRole::Professional))->getJson(api($s['org'], '/offline'))->assertForbidden();
    $this->actingAs($s['owner'])->postJson(api($s['org'], '/offline/devices'), ['unit_id' => $s['unit']->id, 'name' => 'Ruim', 'public_key' => base64_encode('lixo')])->assertStatus(422);
});
