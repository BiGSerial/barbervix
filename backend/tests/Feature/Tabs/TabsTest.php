<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Support\Allocation;

/** Agendamento 09:00 (Corte R$45 + Barba R$35), check-in, chamada e início: devolve a comanda. */
function startedTab(array $s): array
{
    at('08:50');
    $appointment = book($s['org'], $s, '09:00', [$s['corte'], $s['barba']])->assertCreated()->json('data.id');
    test()->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated();
    at('09:00');
    $visit = callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->json('data.id');
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'start'])->assertOk();
    $tab = test()->getJson(api($s['org'], '/queue'))->json('data.active.0.tab.id');

    return [$visit, $tab];
}

function tabApi(array $s, string $tab, string $path = ''): string
{
    return api($s['org'], "/tabs/{$tab}{$path}");
}

it('rateia pelo maior resto e a soma bate com o total', function () {
    expect(Allocation::largestRemainder(100, ['a' => 1, 'b' => 1, 'c' => 1]))->toBe(['a' => 34, 'b' => 33, 'c' => 33])
        ->and(array_sum(Allocation::largestRemainder(1001, [4500, 3500, 999])))->toBe(1001)
        ->and(Allocation::largestRemainder(0, [10, 20]))->toBe([0, 0]);
});

it('iniciar o atendimento abre a comanda com os serviços e preços do agendamento', function () {
    $s = agendaScenario();
    [, $tab] = startedTab($s);

    $res = $this->getJson(tabApi($s, $tab))->assertOk();
    expect($res->json('data.number'))->toBe(1)
        ->and($res->json('data.status'))->toBe('open')
        ->and(collect($res->json('data.items'))->pluck('name')->all())->toBe(['Corte', 'Barba'])
        ->and($res->json('data.items.0.professional.name'))->toBe('João S.')
        ->and($res->json('data.totals.total_cents'))->toBe(8000)
        ->and($res->json('data.totals.total_label'))->toBe('R$ 80,00')
        ->and($res->json('data.times.started'))->toBe('09:00');
});

it('calcula descontos, cortesia, desconto geral rateado e acréscimo', function () {
    $s = agendaScenario();
    [, $tab] = startedTab($s);
    $t = $this->getJson(tabApi($s, $tab))->json('data');
    [$corte, $barba] = [$t['items'][0]['id'], $t['items'][1]['id']];

    // 10% no corte: R$ 4,50.
    $t = $this->postJson(tabApi($s, $tab, "/items/{$corte}/adjust"), ['version' => $t['version'], 'courtesy' => false, 'discount' => ['type' => 'percent', 'value' => 10], 'reason' => 'Cliente fiel'])->assertOk()->json('data');
    expect($t['items'][0]['net_cents'])->toBe(4050)->and($t['totals']['subtotal_cents'])->toBe(7550);

    // Desconto geral de R$ 10,00 rateado (4050:3500) e acréscimo de R$ 5,00.
    $t = $this->postJson(tabApi($s, $tab, '/adjust'), ['version' => $t['version'], 'discount' => ['type' => 'amount', 'value' => 1000], 'surcharge_cents' => 500, 'reason' => 'Ajuste combinado'])->assertOk()->json('data');
    expect($t['totals'])->toMatchArray(['gross_cents' => 8000, 'item_discounts_cents' => 450, 'subtotal_cents' => 7550, 'discount_cents' => 1000, 'surcharge_cents' => 500, 'total_cents' => 7050])
        ->and($t['items'][0]['final_cents'] + $t['items'][1]['final_cents'])->toBe(6550)
        ->and($t['items'][0]['final_cents'])->toBe(3514); // 4050 − 536

    // Cortesia na barba: líquido zero, substitui desconto.
    $t = $this->postJson(tabApi($s, $tab, "/items/{$barba}/adjust"), ['version' => $t['version'], 'courtesy' => true, 'discount' => null, 'reason' => 'Aniversário'])->assertOk()->json('data');
    expect($t['items'][1]['net_cents'])->toBe(0)->and($t['items'][1]['discount_label'])->toBe('Cortesia')
        ->and($t['totals']['courtesies_cents'])->toBe(3500)->and($t['totals']['total_cents'])->toBe(4050 - 1000 + 500);

    $actions = inOrg($s['org'], fn () => AuditLog::query()->where('auditable_id', $tab)->pluck('action')->all());
    expect($actions)->toContain('tab.opened', 'tab.item_discounted', 'tab.adjusted', 'tab.item_courtesy');
});

it('recusa desconto acima do valor, sem motivo e percentual inválido', function () {
    $s = agendaScenario();
    [, $tab] = startedTab($s);
    $t = $this->getJson(tabApi($s, $tab))->json('data');
    $corte = $t['items'][0]['id'];

    $this->postJson(tabApi($s, $tab, "/items/{$corte}/adjust"), ['version' => $t['version'], 'courtesy' => false, 'discount' => ['type' => 'amount', 'value' => 4501], 'reason' => 'Teste'])
        ->assertStatus(422)->assertJsonPath('error.code', 'discount_too_high');
    $this->postJson(tabApi($s, $tab, "/items/{$corte}/adjust"), ['version' => $t['version'], 'courtesy' => false, 'discount' => ['type' => 'percent', 'value' => 150], 'reason' => 'Teste'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_percent');
    $this->postJson(tabApi($s, $tab, '/adjust'), ['version' => $t['version'], 'discount' => ['type' => 'amount', 'value' => 100], 'surcharge_cents' => 0])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $this->postJson(tabApi($s, $tab, '/adjust'), ['version' => $t['version'], 'discount' => ['type' => 'amount', 'value' => 8001], 'surcharge_cents' => 0, 'reason' => 'Teste'])
        ->assertStatus(422)->assertJsonPath('error.code', 'discount_too_high');
});

it('recepção lança serviço mas não dá desconto; versão antiga dá tab_changed; inclusão é idempotente', function () {
    $s = agendaScenario();
    [, $tab] = startedTab($s);
    $reception = makeMember($s['org'], SystemRole::Cashier);
    $t = $this->actingAs($reception)->getJson(tabApi($s, $tab))->assertOk()->json('data');
    expect($t['allowed_actions'])->toContain('add_item', 'close')->not->toContain('adjust', 'cancel');

    $id = (string) Str::uuid7();
    $added = $this->postJson(tabApi($s, $tab, '/items'), ['version' => $t['version'], 'id' => $id, 'service_id' => $s['barba'], 'quantity' => 2])->assertCreated()->json('data');
    expect($added['items'])->toHaveCount(3)->and($added['totals']['total_cents'])->toBe(8000 + 7000);
    // Repetição do mesmo pedido (versão já mudou): devolve a comanda sem duplicar.
    $this->postJson(tabApi($s, $tab, '/items'), ['version' => $t['version'], 'id' => $id, 'service_id' => $s['barba'], 'quantity' => 2])->assertCreated()->assertJsonCount(3, 'data.items');

    $this->postJson(tabApi($s, $tab, '/items'), ['version' => $t['version'], 'service_id' => $s['corte']])
        ->assertStatus(409)->assertJsonPath('error.code', 'tab_changed')->assertJsonPath('error.details.version', $added['version']);

    $this->postJson(tabApi($s, $tab, "/items/{$t['items'][0]['id']}/adjust"), ['version' => $added['version'], 'courtesy' => true, 'reason' => 'Teste'])->assertForbidden();
    $this->postJson(tabApi($s, $tab, '/cancel'), ['version' => $added['version'], 'reason' => 'Teste'])->assertStatus(409);
});

it('finalizar o atendimento fecha a comanda; fechada não aceita item; reabre e cancela com motivo', function () {
    $s = agendaScenario();
    [$visit, $tab] = startedTab($s);
    $this->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'finish'])->assertOk();

    $t = $this->getJson(tabApi($s, $tab))->assertJsonPath('data.status', 'closed')->assertJsonPath('data.status_label', 'Aguardando pagamento')->json('data');
    $this->postJson(tabApi($s, $tab, '/items'), ['version' => $t['version'], 'service_id' => $s['corte']])->assertStatus(409)->assertJsonPath('error.code', 'tab_not_open');

    $t = $this->postJson(tabApi($s, $tab, '/reopen'), ['version' => $t['version']])->assertOk()->assertJsonPath('data.status', 'open')->json('data');
    $this->postJson(tabApi($s, $tab, '/cancel'), ['version' => $t['version']])->assertStatus(422);
    $this->postJson(tabApi($s, $tab, '/cancel'), ['version' => $t['version'], 'reason' => 'Cliente desistiu do serviço'])->assertOk()->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.allowed_actions', []);
});

it('comanda sem itens não fecha e finalizar a mantém aberta', function () {
    $s = agendaScenario();
    at('09:00');
    $visit = walkIn($s['org'], $s['unit']->id, 'Marcos Paulo');
    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk();
    $this->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'start'])->assertOk();
    $tab = $this->getJson(api($s['org'], '/tabs'))->assertOk()->assertJsonPath('data.0.name', 'Marcos Paulo')->json('data.0.id');
    $t = $this->getJson(tabApi($s, $tab))->json('data');
    expect($t['items'])->toBe([])->and($t['allowed_actions'])->not->toContain('close');
    $this->postJson(tabApi($s, $tab, '/close'), ['version' => $t['version']])->assertStatus(409)->assertJsonPath('error.code', 'tab_empty');

    $this->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'finish'])->assertOk();
    $this->getJson(tabApi($s, $tab))->assertJsonPath('data.status', 'open');
});

it('profissional vê e lança só nas próprias comandas', function () {
    $s = agendaScenario();
    [, $tab] = startedTab($s);
    $pedro = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]);
    $user = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$pedro}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();

    $this->actingAs($user)->getJson(tabApi($s, $tab))->assertNotFound();
    $this->actingAs($user)->getJson(api($s['org'], '/tabs'))->assertOk()->assertJsonCount(0, 'data');

    $joaoUser = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($joaoUser, $s['org'])->id])->assertOk();
    $t = $this->actingAs($joaoUser)->getJson(tabApi($s, $tab))->assertOk()->json('data');
    expect($t['allowed_actions'])->toBe(['add_item']);
    $this->actingAs($joaoUser)->postJson(tabApi($s, $tab, '/items'), ['version' => $t['version'], 'service_id' => $s['corte']])->assertCreated();
    $this->actingAs($joaoUser)->getJson(api($s['org'], '/tabs'))->assertJsonCount(1, 'data');
});

it('numera as comandas por unidade e dia', function () {
    $s = agendaScenario();
    at('09:00');
    $ids = [walkIn($s['org'], $s['unit']->id, 'Ana Costa'), walkIn($s['org'], $s['unit']->id, 'Bia Lopes')];
    foreach ($ids as $visit) {
        $this->postJson(api($s['org'], '/tabs'), ['visit_id' => $visit])->assertCreated();
    }
    $this->postJson(api($s['org'], '/tabs'), ['visit_id' => $ids[0]])->assertOk(); // já existe
    expect(collect($this->getJson(api($s['org'], '/tabs'))->json('data'))->pluck('number')->all())->toBe([2, 1])
        ->and($this->getJson(api($s['org'], '/tabs?q=%232'))->json('data.0.name'))->toBe('Bia Lopes');
});
