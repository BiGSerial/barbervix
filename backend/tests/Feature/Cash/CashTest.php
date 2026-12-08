<?php

use App\Domain\Access\SystemRole;
use App\Models\Payment;
use Illuminate\Testing\TestResponse;

/** Comanda fechada de R$ 80,00 (Corte 45 + Barba 35) pronta para receber. */
function payableTab(array $s): array
{
    at('08:50');
    $appointment = book($s['org'], $s, '09:00', [$s['corte'], $s['barba']])->assertCreated()->json('data.id');
    test()->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated();
    at('09:00');
    $visit = callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->json('data.id');
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'start'])->assertOk();
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'finish'])->assertOk();
    $tab = test()->getJson(api($s['org'], '/tabs'))->json('data.0.id');

    return test()->getJson(api($s['org'], "/tabs/{$tab}"))->assertJsonPath('data.status', 'closed')->json('data');
}

function methods(array $s): array
{
    return collect(test()->getJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods"))->json('data'))->pluck('id', 'kind')->all();
}

function openCash(array $s, int $opening = 10000): string
{
    return test()->postJson(api($s['org'], '/cash/open'), ['unit_id' => $s['unit']->id, 'opening_cents' => $opening])->assertCreated()->json('data.id');
}

function pay(array $s, array $tab, array $parts, ?string $requestId = null): TestResponse
{
    return test()->postJson(api($s['org'], "/tabs/{$tab['id']}/pay"), ['version' => $tab['version'], 'request_id' => $requestId ?? (string) Str::uuid7(), 'parts' => $parts]);
}

it('unidade nasce com as formas padrão e só um caixa aberto por vez', function () {
    $s = agendaScenario();
    expect(array_keys(methods($s)))->toBe(['cash', 'pix', 'debit', 'credit']);
    openCash($s);
    $this->postJson(api($s['org'], '/cash/open'), ['unit_id' => $s['unit']->id, 'opening_cents' => 0])->assertStatus(409)->assertJsonPath('error.code', 'cash_already_open');
});

it('não recebe sem caixa aberto nem com soma diferente do total', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $m = methods($s);
    pay($s, $tab, [['method_id' => $m['pix'], 'amount_cents' => 8000]])->assertStatus(409)->assertJsonPath('error.code', 'cash_closed');
    openCash($s);
    pay($s, $tab, [['method_id' => $m['pix'], 'amount_cents' => 7000]])->assertStatus(422)->assertJsonPath('error.code', 'amount_mismatch')
        ->assertJsonPath('error.details.remaining_cents', 1000);
});

it('recebe dividido com troco calculado no servidor, é idempotente e torna a comanda imutável', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $m = methods($s);
    openCash($s);

    $preview = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/payment-preview"), ['parts' => [
        ['method_id' => $m['cash'], 'amount_cents' => 3000, 'received_cents' => 5000], ['method_id' => $m['debit'], 'amount_cents' => 5000, 'reference' => 'NSU 123456'],
    ]])->assertOk()->json('data');
    expect($preview)->toMatchArray(['remaining_cents' => 0, 'change_cents' => 2000, 'change_label' => 'R$ 20,00', 'valid' => true]);

    $request = (string) Str::uuid7();
    $parts = [['method_id' => $m['cash'], 'amount_cents' => 3000, 'received_cents' => 5000], ['method_id' => $m['debit'], 'amount_cents' => 5000, 'reference' => 'NSU 123456']];
    $paid = pay($s, $tab, $parts, $request)->assertOk()->assertJsonPath('data.status', 'paid')->json('data');
    expect($paid['payments'])->toHaveCount(2)->and($paid['payments'][0]['change_label'])->toBe('R$ 20,00')
        ->and($paid['allowed_actions'])->toContain('refund', 'receipt')->not->toContain('add_item', 'reopen', 'cancel', 'pay');
    pay($s, $tab, $parts, $request)->assertOk()->assertJsonPath('data.status', 'paid');
    expect(inOrg($s['org'], fn () => Payment::query()->count()))->toBe(2);

    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $paid['version']])->assertStatus(409);
    $receipt = $this->getJson(api($s['org'], "/tabs/{$tab['id']}/receipt"))->assertOk()->json('data');
    expect($receipt['total_label'])->toBe('R$ 80,00')->and($receipt['notice'])->toContain('Não é documento fiscal')
        ->and($receipt['payments'][0])->toMatchArray(['method' => 'Dinheiro', 'received_label' => 'R$ 50,00', 'change_label' => 'R$ 20,00']);
});

it('recusa referência com cara de cartão e troco em forma que não é dinheiro', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $m = methods($s);
    openCash($s);
    pay($s, $tab, [['method_id' => $m['credit'], 'amount_cents' => 8000, 'reference' => '4111 1111 1111 1111']])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_payment')->assertJsonStructure(['error' => ['fields' => ['parts.0.reference']]]);
    pay($s, $tab, [['method_id' => $m['pix'], 'amount_cents' => 8000, 'received_cents' => 9000]])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['parts.0.received_cents']]]);
    pay($s, $tab, [['method_id' => $m['cash'], 'amount_cents' => 4000], ['method_id' => $m['cash'], 'amount_cents' => 4000]])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['parts']]]);
});

it('estorno gera linhas negativas, devolve a comanda para cobrança e exige gerência', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $m = methods($s);
    openCash($s);
    $paid = pay($s, $tab, [['method_id' => $m['pix'], 'amount_cents' => 8000]])->assertOk()->json('data');

    $reception = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($reception)->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertOk()->json('data.allowed_actions');
    $this->actingAs($reception)->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Forma errada'])->assertForbidden();

    $refunded = $this->actingAs($s['owner'])->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Era cartão, não Pix'])
        ->assertOk()->assertJsonPath('data.status', 'closed')->json('data');
    expect(collect($refunded['payments'])->pluck('amount_label')->all())->toBe(['R$ 80,00', '-R$ 80,00']);

    // Paga de novo com a forma certa.
    pay($s, $refunded, [['method_id' => $m['credit'], 'amount_cents' => 8000]])->assertOk()->assertJsonPath('data.status', 'paid');
});

it('reforço, sangria limitada ao dinheiro e fechamento cego com justificativa e idempotência', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $m = methods($s);
    $session = openCash($s, 10000);
    pay($s, $tab, [['method_id' => $m['cash'], 'amount_cents' => 3000, 'received_cents' => 5000], ['method_id' => $m['pix'], 'amount_cents' => 5000]])->assertOk();
    $mov = fn ($kind, $cents) => $this->postJson(api($s['org'], "/cash-sessions/{$session}/movements"), ['kind' => $kind, 'amount_cents' => $cents, 'reason' => 'Teste de caixa']);
    $mov('supply', 2000)->assertOk();
    $mov('withdrawal', 15001)->assertStatus(422)->assertJsonPath('error.code', 'insufficient_cash');
    $mov('withdrawal', 5000)->assertOk();

    // Recepção (cega) não vê o esperado; dono vê: dinheiro 100 + 30 + 20 − 50 = 100; Pix 50.
    $reception = makeMember($s['org'], SystemRole::Cashier);
    expect($this->actingAs($reception)->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))->toBeNull();
    $expected = collect($this->actingAs($s['owner'])->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))->pluck('expected_cents', 'method')->all();
    expect($expected)->toBe(['Dinheiro' => 10000, 'Pix' => 5000, 'Cartão de débito' => 0, 'Cartão de crédito' => 0]);

    // Recepção não fecha caixa aberto por outra pessoa.
    $close = fn (array $counts, ?string $req = null) => $this->postJson(api($s['org'], "/cash-sessions/{$session}/close"), ['request_id' => $req ?? (string) Str::uuid7(), 'counts' => $counts]);
    $this->actingAs($reception);
    $close([])->assertForbidden();

    $this->actingAs($s['owner']);
    $counts = [['method_id' => $m['cash'], 'informed_cents' => 9900], ['method_id' => $m['pix'], 'informed_cents' => 5000],
        ['method_id' => $m['debit'], 'informed_cents' => 0], ['method_id' => $m['credit'], 'informed_cents' => 0]];
    $close($counts)->assertStatus(422)->assertJsonPath('error.code', 'justification_required')
        ->assertJsonStructure(['error' => ['fields' => ["counts.{$m['cash']}.justification"]]]);
    $close(array_slice($counts, 1))->assertStatus(422);

    $counts[0]['justification'] = 'Moeda de R$ 1 faltando';
    $req = (string) Str::uuid7();
    $closed = $close($counts, $req)->assertOk()->assertJsonPath('data.status', 'closed')->json('data');
    expect(collect($closed['counts'])->firstWhere('method', 'Dinheiro'))->toMatchArray(['expected_label' => 'R$ 100,00', 'informed_label' => 'R$ 99,00', 'difference_label' => '-R$ 1,00']);
    $close($counts, $req)->assertOk();
    $close($counts)->assertStatus(409)->assertJsonPath('error.code', 'cash_already_closed');
});

it('comanda de total zero é paga sem formas', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $tab['version']])->json('data');
    foreach ($t['items'] as $item) {
        $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/items/{$item['id']}/adjust"), ['version' => $t['version'], 'courtesy' => true, 'reason' => 'Inauguração'])->json('data');
    }
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/close"), ['version' => $t['version']])->assertOk()->json('data');
    openCash($s);
    pay($s, $t, [])->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payments', []);
});

it('profissional não opera o caixa; dinheiro não pode ser desativado', function () {
    $s = agendaScenario();
    $pro = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($pro)->getJson(api($s['org'], '/cash'))->assertForbidden();
    $m = methods($s);
    $this->actingAs($s['owner'])->patchJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods/{$m['cash']}"), ['active' => false])->assertStatus(409);
    $this->postJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods"), ['name' => 'Vale-presente', 'kind' => 'other'])->assertCreated();
    $this->postJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods"), ['name' => 'Dinheiro 2', 'kind' => 'cash'])->assertStatus(409);
});
