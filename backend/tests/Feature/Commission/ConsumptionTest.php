<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\ProfessionalConsumption;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Entrega 1.15: consumo do profissional, vales e bônus registrados e recibo discriminado. */

/** Refrigerante com preço normal R$ 6,00, custo R$ 2,50 e, opcionalmente, preço para a equipe. */
function soda(array $s, ?int $staffPrice = null, int $stock = 10): string
{
    $id = test()->actingAs($s['owner'])->postJson(api($s['org'], '/products'), [
        'name' => 'Refrigerante lata', 'price_cents' => 600, 'cost_cents' => 250, 'staff_price_cents' => $staffPrice,
    ])->assertCreated()->json('data.id');
    test()->postJson(api($s['org'], "/products/{$id}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => $stock])->assertSuccessful();

    return $id;
}

function consume(array $s, string $product, int $quantity = 1, array $extra = []): TestResponse
{
    return test()->postJson(api($s['org'], '/consumptions'), $extra + ['unit_id' => $s['unit']->id, 'product_id' => $product, 'quantity' => $quantity]);
}

function sodaStock(array $s, string $product): int
{
    return test()->actingAs($s['owner'])->getJson(api($s['org'], "/products/{$product}?unit_id={$s['unit']->id}"))->assertOk()->json('data.stock.quantity');
}

it('o profissional lança o próprio consumo, com data e preço da equipe; o estoque baixa; repetir não duplica (K1–K5)', function () {
    $s = agendaScenario();
    $product = soda($s, staffPrice: 400);
    $pedro = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]);
    $joao = joaoUser($s);

    $this->actingAs($joao);
    consume($s, $product, 1, ['professional_id' => $pedro])->assertForbidden();
    $id = (string) Str::uuid7();
    $row = consume($s, $product, 2, ['id' => $id])->assertCreated()->json('data');
    expect($row)->toMatchArray(['product' => 'Refrigerante lata', 'quantity' => 2, 'total_label' => 'R$ 8,00', 'unit_price_label' => 'R$ 4,00',
        'staff_price' => true, 'status' => 'open', 'at_label' => '01/03/2027 08:00', 'allowed_actions' => []])
        ->and($row['professional']['id'])->toBe($s['joao']);
    consume($s, $product, 2, ['id' => $id])->assertOk();
    $this->postJson(api($s['org'], "/consumptions/{$id}/cancel"), ['reason' => 'Engano'])->assertForbidden(); // K6

    $c = inOrg($s['org'], fn () => ProfessionalConsumption::query()->findOrFail($id));
    expect($c->regular_price_cents)->toBe(600)->and($c->unit_cost_cents)->toBe(250)->and($c->business_date->toDateString())->toBe('2027-03-01');
    expect(sodaStock($s, $product))->toBe(8);

    // recepção lança para qualquer profissional; sem estoque é recusado
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    consume($s, $product, 1, ['professional_id' => $pedro])->assertCreated()->assertJsonPath('data.professional.name', 'Pedro A.');
    consume($s, $product, 10, ['professional_id' => $pedro])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
    $list = $this->getJson(api($s['org'], '/consumptions?unit_id='.$s['unit']->id))->assertOk();
    expect($list->json('data'))->toHaveCount(2)->and($list->json('meta.open_label'))->toBe('R$ 12,00');
    // o profissional só vê o próprio
    expect($this->actingAs($joao)->getJson(api($s['org'], '/consumptions?unit_id='.$s['unit']->id))->json('data'))->toHaveCount(1);
    expect($this->getJson(api($s['org'], '/consumptions'))->assertOk()->json('data'))->toHaveCount(1); // sem unidade: Meus ganhos
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'consumption.created')->count()))->toBe(2);
});

it('cancelar devolve o estoque; descontado num recibo não cancela (K6–K7)', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $product = soda($s);
    $id = consume($s, $product, 1, ['professional_id' => $s['joao']])->assertCreated()->json('data.id');
    $this->postJson(api($s['org'], "/consumptions/{$id}/cancel"), ['reason' => 'Lançado errado'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson(api($s['org'], "/consumptions/{$id}/cancel"), ['reason' => 'De novo'])->assertStatus(409)->assertJsonPath('error.code', 'invalid_status');
    expect(sodaStock($s, $product))->toBe(10);

    $settled = consume($s, $product, 1, ['professional_id' => $s['joao']])->json('data.id');
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->assertCreated();
    $this->postJson(api($s['org'], "/consumptions/{$settled}/cancel"), ['reason' => 'Tarde'])->assertStatus(409)->assertJsonPath('error.code', 'consumption_settled');
});

it('o acerto desconta consumo, vales e bônus com data e discrimina tudo no recibo (K8–K14, K17–K21)', function () {
    $s = agendaScenario();
    releasedCommission($s); // R$ 32,00 de comissão: corte + barba
    $product = soda($s);
    consume($s, $product, 2, ['professional_id' => $s['joao']])->assertCreated();
    at('10:30');
    consume($s, $product, 1, ['professional_id' => $s['joao']])->assertCreated();
    adjust($s, 'advance', 1000, 'Vale para o almoço');
    adjust($s, 'bonus', 500, 'Meta da semana');
    $q = http_build_query(['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'until' => '2027-03-01']);
    $preview = $this->getJson(api($s['org'], "/commission-payouts/preview?{$q}"))->assertOk()->json('data');
    expect($preview)->toMatchArray(['consumption_count' => 2, 'consumption_label' => 'R$ 18,00', 'adjustment_count' => 2, 'net_label' => 'R$ 9,00', 'can_issue' => true]);

    $p = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s, ['expected_count' => 2, 'expected_consumption' => 1]))
        ->assertStatus(409)->assertJsonPath('error.code', 'entries_changed');
    $p = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s, ['expected_count' => 2, 'expected_consumption' => 2, 'expected_adjustments' => 2]))
        ->assertCreated()->json('data');
    $d = $p['document'];
    expect($p['net_label'])->toBe('R$ 9,00')
        ->and($d['version'])->toBe(2)
        ->and($d['service_items'])->toHaveCount(2)
        ->and($d['service_quantity'])->toBe(2)
        ->and(collect($d['service_items'])->pluck('quantity')->all())->toBe([1, 1])
        ->and($d['consumption_items'])->toBe([['name' => 'Refrigerante lata', 'quantity' => 3, 'total' => 'R$ 18,00']])
        ->and(collect($d['consumptions'])->pluck('at')->all())->toBe(['01/03/2027 09:00', '01/03/2027 10:30'])
        ->and($d['totals'])->toMatchArray(['commission' => 'R$ 32,00', 'bonus' => 'R$ 5,00', 'advance' => 'R$ 10,00', 'consumption' => 'R$ 18,00', 'net' => 'R$ 9,00'])
        ->and(collect($d['lines'])->pluck('date')->unique()->all())->toBe(['01/03/2027']);
    expect(inOrg($s['org'], fn () => ProfessionalConsumption::query()->where('status', 'settled')->count()))->toBe(2);
    $pdf = $this->get(api($s['org'], "/commission-payouts/{$p['id']}/pdf"))->assertOk();
    if (getenv('DUMP_PDF')) {
        file_put_contents((string) getenv('DUMP_PDF'), (string) $pdf->getContent());
    }

    // cancelar o acerto devolve consumo e vales para a conta
    $this->postJson(api($s['org'], "/commission-payouts/{$p['id']}/cancel"), ['reason' => 'Refazer'])->assertOk();
    expect(inOrg($s['org'], fn () => ProfessionalConsumption::query()->where('status', 'open')->whereNull('payout_id')->count()))->toBe(2);
    $this->getJson(api($s['org'], "/commission-payouts/preview?{$q}"))->assertJsonPath('data.net_label', 'R$ 9,00');

    // consumo maior que a comissão é recusado (K10)
    consume($s, $product, 5, ['professional_id' => $s['joao']])->assertCreated();
    $this->getJson(api($s['org'], "/commission-payouts/preview?{$q}"))->assertJsonPath('data.can_issue', false);
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->assertStatus(422)->assertJsonPath('error.code', 'invalid_total')
        ->assertJsonPath('error.message', fn ($m) => str_contains($m, 'consumo'));
});

it('vale e bônus: só a gerência registra, com data até 31 dias atrás; o profissional vê os próprios (K17–K18)', function () {
    $s = agendaScenario();
    $base = ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'kind' => 'advance', 'amount_cents' => 1000, 'method' => 'pix', 'description' => 'Vale'];
    $this->postJson(api($s['org'], '/adjustments'), $base + ['occurred_on' => '2027-03-02'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_date');
    $this->postJson(api($s['org'], '/adjustments'), $base + ['occurred_on' => '2027-01-01'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_date');
    $this->postJson(api($s['org'], '/adjustments'), ['method' => null] + $base + ['occurred_on' => '2027-02-20'])->assertStatus(422);
    $this->postJson(api($s['org'], '/adjustments'), $base + ['occurred_on' => '2027-02-20'])->assertCreated()
        ->assertJsonPath('data.date_label', '20/02/2027')->assertJsonPath('data.method_label', 'Pix')->assertJsonPath('data.amount_label', '− R$ 10,00');

    $joao = joaoUser($s);
    $this->actingAs($joao)->postJson(api($s['org'], '/adjustments'), $base + ['occurred_on' => '2027-03-01'])->assertForbidden();
    $this->getJson(api($s['org'], '/adjustments?'.http_build_query(['unit_id' => $s['unit']->id, 'from' => '2027-02-01', 'to' => '2027-03-01'])))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.allowed_actions', []);
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier))->postJson(api($s['org'], '/adjustments'), $base + ['occurred_on' => '2027-03-01'])->assertForbidden();
});
