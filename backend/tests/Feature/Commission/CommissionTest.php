<?php

use App\Domain\Access\SystemRole;
use App\Models\CommissionEntry;
use App\Models\Professional;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function rule(array $s, array $data): TestResponse
{
    return test()->postJson(api($s['org'], '/commission-rules'), $data + ['valid_from' => '2027-03-01']);
}

/** Lançamentos por item: ['Corte' => [valor, situação], ...]. */
function entries(array $s): array
{
    return inOrg($s['org'], fn () => CommissionEntry::query()->orderBy('created_at')->get()
        ->map(fn ($e) => [$e->item_name, $e->amount_cents, $e->status, $e->base_cents])->all());
}

function payAll(array $s, array $tab): array
{
    return pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => $tab['totals']['total_cents']]])->assertOk()->json('data');
}

function closeCash(array $s, string $session): void
{
    $counts = collect(test()->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))
        ->map(fn ($r) => ['method_id' => $r['method_id'], 'informed_cents' => $r['expected_cents']])->values()->all();
    test()->postJson(api($s['org'], "/cash-sessions/{$session}/close"), ['request_id' => (string) Str::uuid7(), 'counts' => $counts])->assertOk();
}

it('a regra mais específica vence e o fechamento do caixa libera a comissão', function () {
    $s = agendaScenario();
    rule($s, ['type' => 'percent', 'percent_bp' => 4000])->assertCreated();
    rule($s, ['type' => 'percent', 'percent_bp' => 3000, 'unit_id' => $s['unit']->id])->assertCreated();
    rule($s, ['type' => 'percent', 'percent_bp' => 5000, 'service_id' => $s['barba']])->assertCreated();
    rule($s, ['type' => 'percent', 'percent_bp' => 6000, 'service_id' => $s['corte'], 'professional_id' => $s['joao']])->assertCreated();

    $tab = payableTab($s);
    $session = openCash($s);
    payAll($s, $tab);
    expect(entries($s))->toBe([['Corte', 2700, 'expected', 4500], ['Barba', 1750, 'expected', 3500]]);

    $statement = $this->getJson(api($s['org'], '/commissions?from=2027-03-01&to=2027-03-31'))->assertOk()->json('data');
    expect($statement['professionals'][0])->toMatchArray(['expected_label' => 'R$ 44,50', 'released_label' => 'R$ 0,00'])
        ->and($statement['professionals'][0]['entries'][0]['rule'])->toBe('60% · João S. · Corte');

    closeCash($s, $session);
    expect($this->getJson(api($s['org'], '/commissions?from=2027-03-01&to=2027-03-31'))->json('data.professionals.0'))
        ->toMatchArray(['expected_label' => 'R$ 0,00', 'released_label' => 'R$ 44,50']);
});

it('nova regra encerra a anterior do mesmo alcance; vale a regra da data do atendimento', function () {
    $s = agendaScenario();
    $first = rule($s, ['type' => 'percent', 'percent_bp' => 4000])->assertCreated()->json('data.id');
    rule($s, ['type' => 'percent', 'percent_bp' => 5000, 'valid_from' => '2027-03-10'])->assertCreated();
    rule($s, ['type' => 'percent', 'percent_bp' => 4500, 'valid_from' => '2027-03-05'])->assertStatus(409)->assertJsonPath('error.code', 'rule_overlap');
    rule($s, ['type' => 'percent', 'percent_bp' => 4500, 'valid_from' => '2027-02-20'])->assertStatus(422);
    $rules = collect($this->getJson(api($s['org'], '/commission-rules'))->assertOk()->json('data'))->keyBy('id');
    expect($rules[$first]['period_label'])->toBe('01/03/2027 a 09/03/2027');

    $tab = payableTab($s); // atendimento em 01/03
    $this->travelTo(CarbonImmutable::parse('2027-03-12 10:00', 'America/Sao_Paulo'));
    openCash($s);
    payAll($s, $tab);
    expect(array_column(entries($s), 1))->toBe([1800, 1400]); // 40%, não 50%
});

it('desconto geral rateado reduz a base, percentual arredonda e valor fixo é limitado à base', function () {
    $s = agendaScenario();
    rule($s, ['type' => 'percent', 'percent_bp' => 3333])->assertCreated();
    rule($s, ['type' => 'fixed', 'amount_cents' => 5000, 'service_id' => $s['barba']])->assertCreated();
    $tab = payableTab($s);
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $tab['version']])->json('data');
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/adjust"), ['version' => $t['version'], 'discount' => ['type' => 'amount', 'value' => 500], 'surcharge_cents' => 1000, 'reason' => 'Promoção'])->assertOk()->json('data');
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/close"), ['version' => $t['version']])->assertOk()->json('data');
    openCash($s);
    payAll($s, $t);
    // Corte 4500 − 281 = 4219 → 33,33% = 1406,19 → 1406. Barba 3500 − 219 = 3281; fixo R$ 50 limitado a 3281.
    expect(entries($s))->toBe([['Corte', 1406, 'expected', 4219], ['Barba', 3281, 'expected', 3281]]);
});

it('cortesia dá zero, salvo regra que paga cortesia', function () {
    $s = agendaScenario();
    rule($s, ['type' => 'percent', 'percent_bp' => 4000])->assertCreated();
    rule($s, ['type' => 'percent', 'percent_bp' => 1000, 'service_id' => $s['corte'], 'pays_courtesy' => true])->assertCreated();
    $tab = payableTab($s);
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $tab['version']])->json('data');
    foreach ($t['items'] as $item) {
        $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/items/{$item['id']}/adjust"), ['version' => $t['version'], 'courtesy' => true, 'reason' => 'Inauguração'])->assertOk()->json('data');
    }
    $t = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/close"), ['version' => $t['version']])->json('data');
    openCash($s);
    pay($s, $t, [])->assertOk();
    expect(entries($s))->toBe([['Corte', 450, 'expected', 4500], ['Barba', 0, 'expected', 0]]);
});

it('estorno cancela o previsto e, depois de liberado, lança negativo', function () {
    $s = agendaScenario();
    rule($s, ['type' => 'percent', 'percent_bp' => 4000])->assertCreated();
    $tab = payableTab($s);
    $session = openCash($s);
    $paid = payAll($s, $tab);
    $back = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Forma errada'])->assertOk()->json('data');
    expect(array_column(entries($s), 2))->toBe(['cancelled', 'cancelled']);

    $paid = payAll($s, $back);
    closeCash($s, $session);
    expect(array_column(entries($s), 2))->toBe(['cancelled', 'cancelled', 'released', 'released']);

    openCash($s);
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Cliente reclamou'])->assertOk();
    expect(array_slice(entries($s), 4))->toBe([['Corte', -1800, 'expected', -4500], ['Barba', -1400, 'expected', -3500]]);
    expect($this->getJson(api($s['org'], '/commissions?from=2027-03-01&to=2027-03-31'))->json('data.professionals.0'))
        ->toMatchArray(['expected_label' => '-R$ 32,00', 'released_label' => 'R$ 32,00']);
});

it('sem regra lança zero; profissional vê só o próprio; recepção não vê comissão', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    payAll($s, $tab);
    expect($this->getJson(api($s['org'], '/commissions?from=2027-03-01&to=2027-03-31'))->json('data.professionals.0.without_rule'))->toBe(2);

    $joaoUser = makeMember($s['org'], SystemRole::Professional);
    $other = makeMember($s['org'], SystemRole::Professional);
    inOrg($s['org'], fn () => Professional::query()->whereKey($s['joao'])->update(['membership_id' => membershipOf($joaoUser, $s['org'])->id]));
    $mine = $this->actingAs($joaoUser)->getJson(api($s['org'], '/commissions?from=2027-03-01&to=2027-03-31&professional_id='.Str::uuid7()))->assertOk()->json();
    expect($mine['meta']['scope'])->toBe('own')->and($mine['data']['professionals'])->toHaveCount(1);
    $theirs = $this->actingAs($other)->getJson(api($s['org'], '/commissions?from=2027-03-01&to=2027-03-31'))->assertOk()->json('data');
    expect($theirs['professionals'])->toBe([])->and($theirs['notice'])->not->toBeNull();
    $this->actingAs($other)->getJson(api($s['org'], '/commission-rules'))->assertForbidden();
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier))->getJson(api($s['org'], '/commissions'))->assertForbidden();
    $this->actingAs($s['owner'])->getJson(api($s['org'], '/commissions?from=2027-01-01&to=2027-03-31'))->assertStatus(422);
});

it('regra futura pode ser excluída; vigente só encerrada', function () {
    $s = agendaScenario();
    $current = rule($s, ['type' => 'percent', 'percent_bp' => 4000])->json('data.id');
    $future = rule($s, ['type' => 'percent', 'percent_bp' => 4000, 'service_id' => $s['corte'], 'valid_from' => '2027-04-01'])->json('data.id');
    $this->deleteJson(api($s['org'], "/commission-rules/{$current}"))->assertStatus(409);
    $this->deleteJson(api($s['org'], "/commission-rules/{$future}"))->assertNoContent();
    $this->postJson(api($s['org'], "/commission-rules/{$current}/end"), ['valid_until' => '2027-03-15'])->assertOk()->assertJsonPath('data.period_label', '01/03/2027 a 15/03/2027');
});
