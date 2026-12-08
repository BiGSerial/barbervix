<?php

use App\Models\AuditLog;

/** Entrega 1.12: nome de exibição, cadeira, segunda chamada. */
function tvToken(array $s): string
{
    return pairDisplay($s, newDisplay($s))[1];
}

it('valida o nome de exibição e usa passagem › cadastro › formato da unidade (N1–N3)', function () {
    $s = agendaScenario();
    at('09:00');
    $client = $s['client'];
    $this->patchJson(api($s['org'], "/clients/{$client}"), ['display_name' => '<b>x</b>'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_display_name');
    $this->patchJson(api($s['org'], "/clients/{$client}"), ['display_name' => '  Carlão   do  Gol '])
        ->assertOk()->assertJsonPath('data.display_name', 'Carlão do Gol');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'client.updated')->latest('id')->firstOrFail()->new_values))
        ->toMatchArray(['display_name' => 'Carlão do Gol']);

    $token = tvToken($s);
    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'client_id' => $client])->assertCreated();
    $this->travel(1)->minutes();
    $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'name' => 'Marcos Paulo Silva', 'display_name' => 'Marquinhos'])->assertCreated();
    $this->travel(1)->minutes();
    walkIn($s['org'], $s['unit']->id, 'Ana Lúcia Souza');
    $next = function () use ($s, $token) {
        $this->travel(10)->seconds(); // relógio parado no teste: chamadas no mesmo instante teriam ordem indefinida
        $id = callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->json('data.id');
        $name = tv($token)->json('data.current.name');
        $this->postJson(api($s['org'], "/visits/{$id}/transition"), ['action' => 'start'])->assertOk();
        $this->postJson(api($s['org'], "/visits/{$id}/transition"), ['action' => 'finish'])->assertOk();

        return $name;
    };
    expect($next())->toBe('Carlão do Gol')   // nome do cadastro
        ->and($next())->toBe('Marquinhos')    // nome da passagem
        ->and($next())->toBe('Ana S.');       // formato da unidade
});

it('o cliente escolhe o nome pelo link e fica salvo no cadastro (N2)', function () {
    $s = agendaScenario();
    $this->patchJson(api($s['org'], "/units/{$s['unit']->id}"), ['latitude' => -20.3194, 'longitude' => -40.3378, 'checkin_radius_m' => 150])->assertOk();
    $id = book($s['org'], $s, '10:00', [$s['corte']])->json('data.id');
    $token = substr($this->getJson(api($s['org'], "/appointments/{$id}/check-in-link"))->json('data.path'), 3);
    at('09:50');
    auth()->forgetGuards();
    $here = ['latitude' => -20.3194, 'longitude' => -40.3378, 'accuracy' => 20];
    $this->postJson("/api/v1/public/check-in/{$token}", $here + ['display_name' => '!!'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_display_name');
    $this->postJson("/api/v1/public/check-in/{$token}", $here + ['display_name' => 'Carlinhos'])->assertOk();
    $this->getJson("/api/v1/public/check-in/{$token}")->assertJsonPath('data.display_name', 'Carlinhos');

    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'client.updated')->firstOrFail());
    expect($log->new_values)->toMatchArray(['display_name' => 'Carlinhos', 'method' => 'Link do cliente']);
});

it('ausente na 1ª chamada volta como próximo; na 2ª sai da fila (N4–N6)', function () {
    $s = agendaScenario();
    at('09:00');
    $token = tvToken($s);
    $first = walkIn($s['org'], $s['unit']->id, 'Marcos Silva');
    $this->travel(1)->minutes();
    walkIn($s['org'], $s['unit']->id, 'Ana Souza');
    $go = fn (string $action) => $this->postJson(api($s['org'], "/visits/{$first}/transition"), ['action' => $action]);

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertJsonPath('data.id', $first);
    $go('missed')->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.second_call', true)
        ->assertJsonPath('data.professional', null);
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'visit.missed_requeued')->exists()))->toBeTrue();

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertJsonPath('data.id', $first); // continua o próximo
    expect(tv($token)->json('data.current.second_call'))->toBeTrue();
    $go('missed')->assertOk()->assertJsonPath('data.status', 'missed');
    expect($go('missed')->status())->toBe(409);

    $go('requeue')->assertOk()->assertJsonPath('data.second_call', false);
});

it('chamar sem cadeira usa a última do profissional hoje e a TV mostra o setor (N7–N8)', function () {
    $s = agendaScenario();
    at('09:00');
    $station = $this->postJson(api($s['org'], "/units/{$s['unit']->id}/stations"), ['name' => 'Cadeira 2', 'sector' => 'Salão de cima'])->json('data.id');
    $token = tvToken($s);
    $a = walkIn($s['org'], $s['unit']->id, 'Marcos Silva');
    walkIn($s['org'], $s['unit']->id, 'Ana Souza');
    $this->postJson(api($s['org'], '/queue/call-next'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'station_id' => $station, 'request_id' => (string) Str::uuid7()])->assertOk();
    expect(tv($token)->json('data.current'))->toMatchArray(['station' => 'Cadeira 2', 'location' => 'Cadeira 2 · Salão de cima', 'second_call' => false]);
    $this->postJson(api($s['org'], "/visits/{$a}/transition"), ['action' => 'start'])->assertOk();
    $this->postJson(api($s['org'], "/visits/{$a}/transition"), ['action' => 'finish'])->assertOk();

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.station.id', $station);
    expect(tv($token)->json('data.history.0'))->toMatchArray(['status' => 'done', 'status_label' => 'Atendido']);
});
