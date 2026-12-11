<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\User;

/** Liga um acesso de Profissional ao Pedro do cenário da fila. */
function linkPedro(array $s): User
{
    $user = makeMember($s['org'], SystemRole::Professional);
    test()->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$s['pedro']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();

    return $user;
}

it('o profissional vê só a própria fila: clientes de outros nem saem do servidor (S1)', function () {
    $s = planScenario();
    $user = linkPedro($s);
    at('09:00');
    walkIn($s['org'], $s['unit']->id, 'Ana', $s['pedro']);
    walkIn($s['org'], $s['unit']->id, 'Bruno', $s['joao']);
    walkIn($s['org'], $s['unit']->id, 'Davi', $s['joao']);

    $all = board($s);
    expect(collect($all['waiting'])->pluck('name')->all())->toBe(['Ana', 'Bruno', 'Davi'])->and($all['scope'])->toBe('unit');

    $this->actingAs($user);
    $mine = board($s);
    expect($mine['scope'])->toBe('own')
        ->and(collect($mine['waiting'])->pluck('name')->all())->toBe(['Ana'])
        ->and($mine['waiting'][0]['position'])->toBe(1)
        ->and($mine['others_waiting'])->toBe(2)
        ->and(collect($mine['professionals'])->pluck('name')->all())->toBe(['Pedro A.'])
        ->and(json_encode($mine))->not->toContain('Bruno');

    // Atende a Ana: os chamados e finalizados também são só dele.
    $ana = callNext($s['org'], $s['unit']->id, $s['pedro'])->assertOk()->json('data.id');
    act($s, $ana, 'start');
    $this->actingAs($s['owner']);
    $bruno = callNext($s['org'], $s['unit']->id, $s['joao'])->json('data.id');
    $this->actingAs($user);
    expect(collect(board($s)['active'])->pluck('name')->all())->toBe(['Ana']);
    expect($this->postJson(api($s['org'], "/visits/{$bruno}/transition"), ['action' => 'start'])->status())->toBeGreaterThanOrEqual(403);
});

it('menu do profissional é o espaço dele; cadastro dos colegas fica fechado (S2, S3)', function () {
    $s = planScenario();
    $user = linkPedro($s);

    $res = $this->actingAs($user)->getJson('/api/v1/me')->assertOk();
    expect(collect($res->json('data.organizations.0.navigation'))->pluck('key')->all())
        ->toBe(['my_day', 'agenda', 'tabs', 'earnings', 'my_schedule', 'my_profile'])
        ->and($res->json('data.organizations.0.start_path'))->toBe('meu-dia');

    $this->getJson(api($s['org'], '/professionals'))->assertForbidden();
    $this->getJson(api($s['org'], '/time-blocks'))->assertForbidden();
    $this->getJson(api($s['org'], '/reports/overview'))->assertForbidden();

    // O dono que também atende continua com tudo e ganha o "Meu dia".
    $this->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($s['owner'], $s['org'])->id])->assertOk();
    $keys = collect($this->getJson('/api/v1/me')->json('data.organizations.0.navigation'))->pluck('key');
    expect($keys->take(3)->all())->toBe(['my_day', 'home', 'agenda'])->and($keys)->toContain('queue', 'professionals', 'my_profile');
});

it('meu dia traz os números do próprio dia e da semana (D1)', function () {
    $s = planScenario();
    $user = linkPedro($s);
    at('09:00');
    $ana = walkIn($s['org'], $s['unit']->id, 'Ana', $s['pedro']);
    $this->actingAs($user);
    callNext($s['org'], $s['unit']->id, $s['pedro'])->assertOk();
    act($s, $ana, 'start');
    at('09:25');
    act($s, $ana, 'finish');

    $day = $this->getJson(api($s['org'], '/me/day'))->assertOk()->json('data');
    expect($day['today'])->toMatchArray(['done' => 1, 'service_minutes' => 25, 'average_minutes' => 25])
        ->and($day['week'])->toHaveCount(7)
        ->and(end($day['week']))->toMatchArray(['label' => 'Hoje', 'done' => 1])
        ->and($day['week_total']['done'])->toBe(1);

    // Quem não é profissional não tem "meu dia".
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier))->getJson(api($s['org'], '/me/day'))
        ->assertForbidden()->assertJsonPath('error.code', 'no_professional');
});

it('meu perfil: o profissional escreve a própria apresentação; o texto não vai para o histórico (P1)', function () {
    $s = planScenario();
    $user = linkPedro($s);
    $this->actingAs($user);

    $this->getJson(api($s['org'], '/me/professional'))->assertOk()
        ->assertJsonPath('data.display_name', 'Pedro A.')
        ->assertJsonPath('data.services.0.name', 'Corte')
        ->assertJsonPath('data.numbers.total_done', 0);

    $this->patchJson(api($s['org'], '/me/professional'), ['headline' => '  Degradê   e navalha ', 'bio' => 'Dez anos de tesoura.'])->assertOk()
        ->assertJsonPath('data.headline', 'Degradê e navalha')
        ->assertJsonPath('data.bio', 'Dez anos de tesoura.');
    $this->patchJson(api($s['org'], '/me/professional'), ['headline' => str_repeat('a', 41)])->assertStatus(422);

    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'professional.about_updated')->sole());
    expect($log->new_values)->toBe(['fields' => ['headline', 'bio']])
        ->and(json_encode($log->toArray()))->not->toContain('tesoura');
});

it('visão geral com gráficos: faturamento, atendimentos e horários, só para a gerência (R1)', function () {
    $s = planScenario();
    at('09:00');
    $ana = walkIn($s['org'], $s['unit']->id, 'Ana', $s['pedro']);
    callNext($s['org'], $s['unit']->id, $s['pedro']);
    act($s, $ana, 'start');
    at('09:30');
    act($s, $ana, 'finish');

    $data = $this->getJson(api($s['org'], "/reports/overview?unit_id={$s['unit']->id}&days=7"))->assertOk()->json('data');
    expect($data['totals']['visits'])->toBe(1)
        ->and($data['daily'])->toHaveCount(7)
        ->and(end($data['daily'])['visits'])->toBe(1)
        ->and($data['by_professional'][0])->toMatchArray(['name' => 'Pedro A.', 'visits' => 1])
        ->and($data['by_hour'][0])->toMatchArray(['label' => '09h', 'arrivals' => 1])
        ->and($data['by_weekday'])->toHaveCount(7);

    $this->getJson(api($s['org'], '/reports/overview?days=15'))->assertStatus(422);
});
