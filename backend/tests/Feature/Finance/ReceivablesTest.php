<?php

use App\Models\LedgerEntry;
use App\Models\Receivable;
use App\Models\Tab;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Contas a receber (1.24, F20–F28). Relógio: 01/03/2027 08:00 em São Paulo. */
function methodRows(array $s): array
{
    return collect(test()->getJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods"))->assertOk()->json('data'))->keyBy('kind')->all();
}

function setMethod(array $s, string $id, array $data): TestResponse
{
    return test()->patchJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods/{$id}"), $data);
}

function ledgerSums(array $s): array
{
    return inOrg($s['org'], fn () => ['result' => (int) LedgerEntry::query()->sum('result_cents'), 'cash' => (int) LedgerEntry::query()->sum('cash_cents')]);
}

function receivables(array $s, string $view = 'all'): array
{
    return test()->getJson(api($s['org'], "/finance/receivables?view={$view}"))->assertOk()->json();
}

function setTabClient(array $s, array $tab, ?string $client): void
{
    inOrg($s['org'], fn () => Tab::query()->whereKey($tab['id'])->update(['client_id' => $client]));
}

it('cartão com prazo e taxa vira a receber com taxa no custo e só entra no caixa ao confirmar (F20, F21, F23)', function () {
    $s = agendaScenario();
    $m = methodRows($s);
    setMethod($s, $m['pix']['id'], ['fee_bp' => 100])->assertStatus(422)->assertJsonPath('error.code', 'invalid_fee');
    setMethod($s, $m['credit']['id'], ['settle_days' => 30, 'fee_bp' => 2500])->assertStatus(422);
    setMethod($s, $m['credit']['id'], ['settle_days' => 30, 'fee_bp' => 299])->assertOk()->assertJsonPath('data.fee_label', '2,99%');

    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => $m['credit']['id'], 'amount_cents' => 8000]])->assertOk();

    $list = receivables($s, 'pending');
    expect($list['data'])->toHaveCount(1)
        ->and($list['data'][0])->toMatchArray(['source' => 'card', 'gross_label' => 'R$ 80,00', 'fee_label' => 'R$ 2,39', 'net_label' => 'R$ 77,61', 'expected_on' => '2027-03-31']);
    // receita bruta e taxa no resultado; nada no caixa ainda
    expect(ledgerSums($s))->toBe(['result' => 8000 - 239, 'cash' => 0]);

    $id = $list['data'][0]['id'];
    $this->postJson(api($s['org'], "/finance/receivables/{$id}/receive"), ['received_on' => '2027-03-02'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_date');
    $this->postJson(api($s['org'], '/finance/receivables/receive'), ['ids' => [$id], 'received_on' => '2027-03-01'])->assertOk()->assertJsonPath('data.received', 1);
    expect(ledgerSums($s))->toBe(['result' => 8000 - 239, 'cash' => 7761]);

    $this->postJson(api($s['org'], "/finance/receivables/{$id}/unreceive"), ['reason' => 'Ainda não caiu'])->assertOk()->assertJsonPath('data.status', 'pending');
    expect(ledgerSums($s)['cash'])->toBe(0);
    $this->postJson(api($s['org'], "/finance/receivables/{$id}/cancel"), ['reason' => 'Teste'])->assertStatus(409)->assertJsonPath('error.code', 'cancel_via_tab');
});

it('estorno cancela o cartão pendente e gera estorno a descontar do já recebido (F22)', function () {
    $s = agendaScenario();
    $m = methodRows($s);
    setMethod($s, $m['debit']['id'], ['settle_days' => 1, 'fee_bp' => 100])->assertOk();
    $tab = payableTab($s);
    openCash($s);
    $paid = pay($s, $tab, [['method_id' => $m['debit']['id'], 'amount_cents' => 8000]])->assertOk()->json('data');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Forma errada'])->assertOk();
    expect(collect(receivables($s)['data'])->pluck('status')->all())->toBe(['cancelled'])
        ->and(ledgerSums($s))->toBe(['result' => 0, 'cash' => 0]);

    // segundo pagamento já recebido e depois estornado
    $again = $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data');
    $paid = pay($s, $again, [['method_id' => $m['debit']['id'], 'amount_cents' => 8000]])->assertOk()->json('data');
    $id = collect(receivables($s, 'pending')['data'])->first()['id'];
    $this->postJson(api($s['org'], "/finance/receivables/{$id}/receive"), ['received_on' => '2027-03-01'])->assertOk();
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Cliente desistiu'])->assertOk();
    $pending = receivables($s, 'pending')['data'];
    expect($pending)->toHaveCount(1)->and($pending[0]['net_label'])->toBe('-R$ 80,00')->and($pending[0]['is_reversal'])->toBeTrue();
    $this->postJson(api($s['org'], "/finance/receivables/{$pending[0]['id']}/receive"), ['received_on' => '2027-03-01'])->assertOk();
    // receita estornada; ficou a taxa (a operadora não devolve) e o caixa líquido negativo dela
    expect(ledgerSums($s))->toBe(['result' => -80, 'cash' => 7920 - 8000]);
});

it('fiado: só com cliente e vencimento; fora do caixa; recebido no balcão entra no esperado da forma (F24–F26)', function () {
    $s = agendaScenario();
    $m = methodRows($s);
    expect($m['account']['active'])->toBeFalse();
    setMethod($s, $m['account']['id'], ['active' => true])->assertOk();
    $tab = payableTab($s);
    $session = openCash($s);
    $fiado = fn (array $t, ?string $due) => pay($s, $t, [['method_id' => $m['account']['id'], 'amount_cents' => 5000, 'due_on' => $due], ['method_id' => $m['pix']['id'], 'amount_cents' => 3000]]);

    setTabClient($s, $tab, null); // atendimento sem cliente identificado
    $fiado($tab, '2027-03-15')->assertStatus(422)->assertJsonPath('error.code', 'account_needs_client');
    setTabClient($s, $tab, $s['client']);
    $fiado($tab, '2027-06-01')->assertStatus(422)->assertJsonPath('error.code', 'due_on_out_of_range');
    $fiado($tab, '2027-03-15')->assertOk()->assertJsonPath('data.status', Tab::PAID);

    $expected = collect($this->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))->pluck('expected_cents', 'method')->all();
    expect($expected)->not->toHaveKey('Fiado')->and($expected['Pix'])->toBe(3000);
    $list = receivables($s, 'pending');
    expect($list['meta']['summary']['account_open']['label'])->toBe('R$ 50,00')
        ->and($list['data'][0])->toMatchArray(['source' => 'account', 'client' => 'Carlos Lima', 'expected_on' => '2027-03-15'])
        ->and($list['data'][0]['allowed_actions'])->toContain('receive_at_cash', 'cancel');
    expect(ledgerSums($s))->toBe(['result' => 8000, 'cash' => 3000]); // venda inteira na competência; só o Pix no caixa

    $request = (string) Str::uuid7();
    $this->postJson(api($s['org'], "/finance/receivables/{$list['data'][0]['id']}/receive-at-cash"), ['method_id' => $m['cash']['id'], 'request_id' => $request])->assertOk()
        ->assertJsonPath('data.status', 'received')->assertJsonPath('data.received.at_cash', true);
    $this->postJson(api($s['org'], "/finance/receivables/{$list['data'][0]['id']}/receive-at-cash"), ['method_id' => $m['cash']['id'], 'request_id' => $request])->assertOk();
    $expected = collect($this->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))->pluck('expected_cents', 'method')->all();
    expect($expected['Dinheiro'])->toBe(10000 + 5000)->and(ledgerSums($s))->toBe(['result' => 8000, 'cash' => 8000]);
});

it('fiado cancelado vira perda; entrada avulsa parcelada, recebimento parcial e com juros', function () {
    $s = agendaScenario();
    $rows = $this->postJson(api($s['org'], '/finance/receivables'), [
        'unit_id' => $s['unit']->id, 'category' => 'equipment_sale', 'description' => 'Venda da cadeira antiga', 'amount_cents' => 100000,
        'competence' => '2027-03', 'expected_on' => '2027-03-10', 'installments' => 3,
    ])->assertCreated()->json('data');
    expect(collect($rows)->pluck('net_label')->all())->toBe(['R$ 333,33', 'R$ 333,33', 'R$ 333,34'])
        ->and(collect($rows)->pluck('expected_on')->all())->toBe(['2027-03-10', '2027-04-10', '2027-05-10'])
        ->and(ledgerSums($s))->toBe(['result' => 100000, 'cash' => 0]); // receita uma vez, na competência

    // parcial: R$ 100 agora; saldo de R$ 233,33 fica pendente
    $this->postJson(api($s['org'], "/finance/receivables/{$rows[0]['id']}/receive"), ['received_on' => '2027-03-01', 'received_cents' => 10000, 'partial' => true])->assertOk();
    $rest = collect(receivables($s, 'pending')['data'])->firstWhere('description', 'Saldo · Venda da cadeira antiga (1/3)');
    expect($rest['net_label'])->toBe('R$ 233,33');
    // com juros: recebe R$ 340,00 da parcela de R$ 333,33
    $this->postJson(api($s['org'], "/finance/receivables/{$rows[1]['id']}/receive"), ['received_on' => '2027-03-01', 'received_cents' => 34000])->assertOk();
    expect(ledgerSums($s))->toBe(['result' => 100000 + 667, 'cash' => 10000 + 34000]);
    // desfazer o parcial com o saldo pendente remove o saldo
    $this->postJson(api($s['org'], "/finance/receivables/{$rows[0]['id']}/unreceive"), ['reason' => 'Lançado errado'])->assertOk();
    expect(collect(receivables($s, 'pending')['data'])->pluck('description'))->not->toContain('Saldo · Venda da cadeira antiga (1/3)');

    // avulsa cancelada estorna a receita
    $this->postJson(api($s['org'], "/finance/receivables/{$rows[2]['id']}/cancel"), ['reason' => 'Desistiu'])->assertOk();
    expect(ledgerSums($s)['result'])->toBe(100000 + 667 - 33334);
});

it('aluguel de cadeira recorrente gera um a receber por mês, sem duplicar', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/finance/recurring'), [
        'unit_id' => $s['unit']->id, 'category' => 'chair_rental', 'description' => 'Aluguel da cadeira 3', 'amount_cents' => 60000, 'due_day' => 5, 'starts_on' => '2027-02',
    ])->assertCreated();
    $this->artisan('barbervix:finance-recurring')->assertSuccessful();
    $this->artisan('barbervix:finance-recurring')->assertSuccessful();
    expect(inOrg($s['org'], fn () => Receivable::query()->where('source', 'manual')->pluck('competence')->map->toDateString()->sort()->values()->all()))
        ->toBe(['2027-02-01', '2027-03-01'])
        ->and(ledgerSums($s))->toBe(['result' => 120000, 'cash' => 0]);
    expect($this->getJson(api($s['org'], "/finance/recurring?unit_id={$s['unit']->id}&direction=in"))->assertOk()->json('data'))->toHaveCount(1);
});
