<?php

use App\Support\PrivateStorage;
use App\Domain\Access\SystemRole;
use App\Events\UnitChanged;
use App\Models\AuditLog;
use App\Models\Display;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

function newDisplay(array $s, array $extra = []): string
{
    return test()->postJson(api($s['org'], '/displays'), ['unit_id' => $s['unit']->id, 'name' => 'TV da entrada'] + $extra)
        ->assertCreated()->json('data.id');
}

/** @return array{0: string, 1: string} [código, token] */
function pairDisplay(array $s, string $display): array
{
    $code = test()->postJson(api($s['org'], "/displays/{$display}/pairing"))->assertOk()->json('data.code');
    $token = test()->postJson('/api/v1/tv/pair', ['code' => $code])->assertCreated()->json('data.token');

    return [$code, $token];
}

function tv(string $token): TestResponse
{
    return test()->withToken($token)->getJson('/api/v1/tv/state');
}

it('pareia a TV com código de uso único, guarda só hashes e audita sem segredo', function () {
    $s = agendaScenario();
    $display = newDisplay($s);
    [$code, $token] = pairDisplay($s, $display);

    expect($code)->toMatch('/^\d{6}$/');
    $row = inOrg($s['org'], fn () => Display::query()->find($display));
    expect($row->token_hash)->toBe(hash('sha256', $token))->and($row->pairing_code_hash)->toBeNull();

    $this->postJson('/api/v1/tv/pair', ['code' => $code])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
    tv($token)->assertOk()->assertJsonPath('data.display.name', 'TV da entrada')->assertJsonPath('data.current', null);
    $this->getJson(api($s['org'], '/displays'))->assertJsonPath('data.0.connection', 'paired');

    $logs = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'like', 'display.%')->get());
    expect($logs->pluck('action')->all())->toContain('display.created', 'display.pairing_started', 'display.paired')
        ->and(json_encode($logs->toArray()))->not->toContain($code)->not->toContain($token);
});

it('recusa código vencido e errado; novo código ou desconectar revoga o token', function () {
    $s = agendaScenario();
    $display = newDisplay($s);
    $code = $this->postJson(api($s['org'], "/displays/{$display}/pairing"))->json('data.code');
    $this->travel(11)->minutes();
    $this->postJson('/api/v1/tv/pair', ['code' => $code])->assertStatus(422);
    $this->postJson('/api/v1/tv/pair', ['code' => 'abc'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    [, $token] = pairDisplay($s, $display);
    tv($token)->assertOk();
    pairDisplay($s, $display);
    tv($token)->assertStatus(401)->assertJsonPath('error.code', 'display_unpaired');

    [, $token2] = pairDisplay($s, $display);
    $this->postJson(api($s['org'], "/displays/{$display}/disconnect"))->assertOk()->assertJsonPath('data.connection', 'unpaired');
    tv($token2)->assertStatus(401);
    tv('qualquer-coisa')->assertStatus(401);
});

it('limita tentativas de código por IP', function () {
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/tv/pair', ['code' => '000000'])->assertStatus(422);
    }
    $this->postJson('/api/v1/tv/pair', ['code' => '000000'])->assertStatus(429);
});

it('mostra a chamada em destaque com nome reduzido, cadeira e profissional; rechamada muda o call_key', function () {
    $s = agendaScenario();
    at('09:00');
    $station = $this->postJson(api($s['org'], "/units/{$s['unit']->id}/stations"), ['name' => 'Cadeira 1'])->json('data.id');
    [, $token] = pairDisplay($s, newDisplay($s));
    $visit = walkIn($s['org'], $s['unit']->id, 'Marcos Paulo Silva');
    $this->postJson(api($s['org'], '/queue/call-next'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'station_id' => $station, 'request_id' => (string) Str::uuid7()])->assertOk();

    $state = tv($token)->assertOk()->json('data');
    expect($state['current'])->toMatchArray(['name' => 'Marcos S.', 'station' => 'Cadeira 1', 'professional' => 'João S.'])
        ->and(json_encode($state, JSON_UNESCAPED_UNICODE))->not->toContain('Paulo S')->not->toContain('Silva')->not->toContain('Corte');
    $key = $state['current']['call_key'];

    $this->travel(30)->seconds(); // passou o destaque de 20 s
    expect(tv($token)->json('data.current'))->toBeNull()->and(tv($token)->json('data.history.0.name'))->toBe('Marcos S.');

    $this->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'recall'])->assertOk();
    expect(tv($token)->json('data.current.call_key'))->not->toBe($key);
});

it('respeita o formato de nome da unidade e esconde o profissional quando configurado', function () {
    $s = agendaScenario();
    at('09:00');
    $this->patchJson(api($s['org'], "/units/{$s['unit']->id}"), ['panel_name_format' => 'initials'])->assertOk();
    [, $token] = pairDisplay($s, newDisplay($s, ['show_professional' => false, 'layout' => 'calls']));
    walkIn($s['org'], $s['unit']->id, 'Marcos Paulo');
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk();

    expect(tv($token)->json('data.current'))->toMatchArray(['name' => 'M. P.', 'professional' => null]);
});

it('filtra por setor: chamada de outro setor não aparece, chamada sem cadeira aparece', function () {
    $s = agendaScenario();
    at('09:00');
    $unitApi = api($s['org'], "/units/{$s['unit']->id}/stations");
    $barber = $this->postJson($unitApi, ['name' => 'Cadeira 1', 'sector' => 'Barbearia'])->json('data.id');
    $salon = $this->postJson($unitApi, ['name' => 'Lavatório', 'sector' => 'Salão'])->json('data.id');
    $pedro = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $pedro, $s['unit']->id, [['09:00', '18:00']]);
    [, $token] = pairDisplay($s, newDisplay($s, ['sectors' => ['Salão']]));

    walkIn($s['org'], $s['unit']->id, 'Ana Costa');
    walkIn($s['org'], $s['unit']->id, 'Bia Lopes');
    $call = fn ($pro, $station) => $this->postJson(api($s['org'], '/queue/call-next'), array_filter(['unit_id' => $s['unit']->id, 'professional_id' => $pro, 'station_id' => $station, 'request_id' => (string) Str::uuid7()]))->assertOk();
    $call($s['joao'], $barber);
    expect(tv($token)->json('data.current'))->toBeNull()->and(tv($token)->json('data.history'))->toBe([]);
    $call($pedro, null);
    expect(tv($token)->json('data.current.name'))->toBe('Bia L.');
    unset($salon);
});

it('tela desativada perde o acesso; outra organização não vê a tela', function () {
    $s = agendaScenario();
    $display = newDisplay($s);
    [, $token] = pairDisplay($s, $display);
    $this->patchJson(api($s['org'], "/displays/{$display}"), ['status' => 'inactive'])->assertOk()->assertJsonPath('data.connection', 'inactive');
    tv($token)->assertStatus(401);
    $this->postJson(api($s['org'], "/displays/{$display}/pairing"))->assertStatus(409)->assertJsonPath('error.code', 'display_inactive');

    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');
    $this->actingAs($otherOwner)->patchJson(api($other, "/displays/{$display}"), ['name' => 'Outra TV'])->assertNotFound();
});

it('só a gerência configura o painel', function () {
    $s = agendaScenario();
    $reception = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($reception)->getJson(api($s['org'], '/displays'))->assertForbidden();
    $this->actingAs($reception)->postJson(api($s['org'], '/displays'), ['unit_id' => $s['unit']->id, 'name' => 'TV'])->assertForbidden();
});

it('autoriza canais: equipe na própria unidade, TV só no canal da sua unidade', function () {
    config(['broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's']);
    $s = agendaScenario();
    [, $token] = pairDisplay($s, newDisplay($s));
    $unit = $s['unit']->id;
    $other = inOrg($s['org'], fn () => makeUnit($s['org'], 'Praia'))->id;

    $this->postJson(api($s['org'], '/realtime/auth'), ['socket_id' => '1.2', 'channel_name' => "private-queue.{$unit}"])
        ->assertOk()->assertJsonPath('auth', 'k:'.hash_hmac('sha256', "1.2:private-queue.{$unit}", 's'));
    $this->postJson(api($s['org'], '/realtime/auth'), ['socket_id' => '1.2', 'channel_name' => "private-display.{$unit}"])->assertForbidden();
    $this->postJson(api($s['org'], '/realtime/auth'), ['socket_id' => 'x', 'channel_name' => "private-queue.{$unit}"])->assertStatus(422);

    $this->withToken($token)->postJson('/api/v1/tv/realtime/auth', ['socket_id' => '1.2', 'channel_name' => "private-display.{$unit}"])->assertOk();
    $this->withToken($token)->postJson('/api/v1/tv/realtime/auth', ['socket_id' => '1.2', 'channel_name' => "private-display.{$other}"])->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/tv/realtime/auth', ['socket_id' => '1.2', 'channel_name' => "private-queue.{$unit}"])->assertForbidden();
});

it('avisa os aparelhos nas mudanças da fila, sem dados pessoais', function () {
    $s = agendaScenario();
    at('09:00');
    Event::fake([UnitChanged::class]);
    walkIn($s['org'], $s['unit']->id, 'Marcos Paulo');
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk();

    Event::assertDispatched(UnitChanged::class, fn (UnitChanged $e) => $e->scope === 'queue' && $e->broadcastWith() === ['unit_id' => $s['unit']->id]
        && $e->broadcastAs() === 'queue.changed');
});

it('falha do servidor de tempo real não quebra a chamada', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => ['driver' => 'reverb', 'key' => 'k', 'secret' => 's', 'app_id' => '1',
            'options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false]],
    ]);
    $s = agendaScenario();
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Marcos Paulo');
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.status', 'called');
});

it('mostra um card por profissional com situação e fila, sem nomes de quem espera', function () {
    $s = agendaScenario();
    $pedro = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]); // sem expediente hoje
    [, $token] = pairDisplay($s, newDisplay($s));
    $cards = fn () => collect(tv($token)->assertOk()->json('data.cards'))->keyBy('name')->map(fn ($c) => [$c['status'], $c['detail'], $c['queue']])->all();

    expect(tv($token)->json('data.display.layout'))->toBe('professionals')
        ->and($cards())->toBe(['João S.' => ['away', 'chega às 09:00', 0]]); // Pedro de folga e sem fila: não aparece

    at('09:00');
    $ana = walkIn($s['org'], $s['unit']->id, 'Ana Clara', $s['joao']);
    walkIn($s['org'], $s['unit']->id, 'Bia Souza');
    walkIn($s['org'], $s['unit']->id, 'Caio Lima', $pedro);
    // Bia (sem preferência) conta na fila de quem vai atendê-la: João (1.18). Pedro está de folga.
    expect($cards())->toBe(['João S.' => ['available', null, 2], 'Pedro A.' => ['away', 'folga hoje', 1]])
        ->and(tv($token)->json('data.general_queue'))->toBe(0);

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->assertJsonPath('data.id', $ana);
    $state = tv($token)->json('data');
    expect($cards()['João S.'])->toBe(['calling', 'Ana C.', 1])
        ->and($state['current'])->toMatchArray(['name' => 'Ana C.', 'professional_id' => $s['joao'], 'professional' => 'João S.'])
        ->and(json_encode($state, JSON_UNESCAPED_UNICODE))->not->toContain('Bia')->not->toContain('Caio')->not->toContain('Souza');

    $this->postJson(api($s['org'], "/visits/{$ana}/transition"), ['action' => 'start'])->assertOk();
    expect($cards()['João S.'])->toBe(['in_service', 'desde 09:00', 1]);
    $this->postJson(api($s['org'], "/visits/{$ana}/transition"), ['action' => 'finish'])->assertOk();

    at('12:30');
    expect($cards()['João S.'])->toBe(['break', 'volta às 13:00', 1]); // Bia planejada para a volta
    at('18:30');
    expect($cards()['João S.'])->toBe(['away', 'encerrou o dia', 0])
        ->and(tv($token)->json('data.general_queue'))->toBe(1); // ninguém mais cabe hoje: aguardando um barbeiro livre (F12)
});

it('só a gerência muda o modelo da tela e a mudança fica no histórico', function () {
    $s = agendaScenario();
    $display = newDisplay($s);
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier))->patchJson(api($s['org'], "/displays/{$display}"), ['layout' => 'calls'])->assertForbidden();
    $this->actingAs($s['owner'])->patchJson(api($s['org'], "/displays/{$display}"), ['layout' => 'grade'])->assertStatus(422);
    $this->patchJson(api($s['org'], "/displays/{$display}"), ['layout' => 'calls'])->assertOk()->assertJsonPath('data.layout', 'calls');
    $change = collect($this->getJson(api($s['org'], '/audit-logs?category=displays'))->json('data.0.changes'))->firstWhere('field', 'layout');
    expect($change)->toMatchArray(['label' => 'Modelo da tela', 'from' => 'Profissionais', 'to' => 'Chamadas']);
});

it('a TV só mostra a foto de quem permitiu (1.19b, P5)', function () {
    Storage::fake(PrivateStorage::diskName());
    $s = agendaScenario();
    $barber = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($barber, $s['org'])->id])->assertOk();
    [, $token] = pairDisplay($s, newDisplay($s));

    $this->actingAs($barber);
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('j.jpg', 400, 400)], ['Accept' => 'application/json'])->assertOk();
    at('10:00');
    expect(collect(tv($token)->json('data.cards'))->firstWhere('id', $s['joao'])['photo_url'])->toBeNull();

    $this->actingAs($barber)->patchJson('/api/v1/me/photo', ['visibility' => 'team_and_tv'])->assertOk();
    expect(collect(tv($token)->json('data.cards'))->firstWhere('id', $s['joao'])['photo_url'])->toContain('signature=');
});

it('a TV recebe o tema escolhido pela barbearia (1.21, T5)', function () {
    $s = agendaScenario();
    [, $token] = pairDisplay($s, newDisplay($s));
    expect(tv($token)->json('data.organization.tv_theme'))->toBe('dark');
    $this->patchJson(api($s['org'], '/branding'), ['tv_theme' => 'light', 'theme' => 'navy'])->assertOk();
    expect(tv($token)->json('data.organization'))->toMatchArray(['tv_theme' => 'light'])
        ->and(tv($token)->json('data.organization.palette.theme'))->toBe('navy');
});
