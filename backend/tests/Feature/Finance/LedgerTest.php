<?php

use App\Domain\Access\SystemRole;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Registro financeiro (1.24b, ADR-0010). Relógio: 01/03/2027 08:00 em São Paulo. */
function ledger(array $s): array
{
    return inOrg($s['org'], fn () => LedgerEntry::query()->orderBy('created_at')->get()->map(fn (LedgerEntry $e) => [
        'key' => $e->event_key, 'nature' => $e->nature, 'result' => $e->result_cents, 'cash' => $e->cash_cents, 'reversal' => $e->reversal_of !== null,
    ])->all());
}

function sums(array $rows): array
{
    return ['result' => array_sum(array_column($rows, 'result')), 'cash' => array_sum(array_column($rows, 'cash'))];
}

function setupData(array $s): array
{
    return test()->getJson(api($s['org'], '/finance/setup'))->assertOk()->json('data');
}

it('comanda paga gera receita na competência e recebimento no caixa, sem duplicar ao repetir', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    $request = (string) Str::uuid7();
    $parts = [['method_id' => methods($s)['pix'], 'amount_cents' => 5000], ['method_id' => methods($s)['cash'], 'amount_cents' => 3000]];
    pay($s, $tab, $parts, $request)->assertOk();
    pay($s, $tab, $parts, $request)->assertOk(); // repetição idempotente

    $rows = ledger($s);
    $natures = array_count_values(array_column($rows, 'nature'));
    expect($natures)->toMatchArray(['sale_service' => 1, 'sales_receipt' => 2])
        ->and(sums($rows))->toBe(['result' => 8000, 'cash' => 8000]);

    // o recebimento em dinheiro cai na gaveta da unidade
    $drawer = collect(setupData($s)['financial_accounts'])->firstWhere('kind', 'cash_drawer');
    expect($drawer)->not->toBeNull()
        ->and(inOrg($s['org'], fn () => (int) LedgerEntry::query()->where('financial_account_id', $drawer['id'])->sum('cash_cents')))->toBe(3000);
});

it('estorno da comanda devolve receita, comissão e caixa no dia do estorno', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/commission-rules'), ['type' => 'percent', 'percent_bp' => 4000, 'valid_from' => '2027-03-01'])->assertCreated();
    $tab = payableTab($s);
    openCash($s);
    $paid = pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk()->json('data');
    expect(sums(ledger($s)))->toBe(['result' => 8000 - 3200, 'cash' => 8000]);

    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Forma errada'])->assertOk();
    $rows = ledger($s);
    expect(sums($rows))->toBe(['result' => 0, 'cash' => 0])
        ->and(count(array_filter($rows, fn ($r) => $r['reversal'])))->toBe(4); // receita, comissão do corte e da barba, recebimento
});

it('conta a pagar: despesa na competência ao lançar, saída de caixa ao pagar, juros à parte, sem duplicar', function () {
    $s = agendaScenario();
    $bill = $this->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'maintenance', 'description' => 'Conserto da cadeira', 'amount_cents' => 4000, 'competence' => '2027-02', 'due_on' => '2027-02-25',
    ])->assertCreated()->json('data');
    expect(sums(ledger($s)))->toBe(['result' => -4000, 'cash' => 0]);

    // valor alterado: estorna a despesa anterior e lança a nova (nada em dobro)
    $this->patchJson(api($s['org'], "/finance/bills/{$bill['id']}"), ['amount_cents' => 4500])->assertOk();
    expect(sums(ledger($s)))->toBe(['result' => -4500, 'cash' => 0]);

    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-01', 'method' => 'pix', 'paid_cents' => 4600])->assertOk();
    $rows = ledger($s);
    expect(sums($rows))->toBe(['result' => -4600, 'cash' => -4600])
        ->and(array_column($rows, 'nature'))->toContain('bill_payment', 'financial_expense');

    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/unpay"), ['reason' => 'Lançado errado'])->assertOk();
    expect(sums(ledger($s)))->toBe(['result' => -4500, 'cash' => 0]);
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/cancel"), ['reason' => 'Não era nossa'])->assertOk();
    expect(sums(ledger($s)))->toBe(['result' => 0, 'cash' => 0]);
});

it('compra de estoque não é despesa; pagar com dinheiro da gaveta não duplica a sangria', function () {
    $s = agendaScenario();
    openCash($s, 10000);
    $bill = $this->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'stock', 'description' => 'Pomadas', 'amount_cents' => 3000, 'competence' => '2027-03', 'due_on' => '2027-03-01',
    ])->assertCreated()->json('data');
    expect(ledger($s))->toBe([]);
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-01', 'method' => 'cash_drawer'])->assertOk();
    $rows = ledger($s);
    expect($rows)->toHaveCount(1)->and(sums($rows))->toBe(['result' => 0, 'cash' => -3000]);
});

it('aporte, empréstimo e transferência mexem no caixa e não no resultado; pró-labore é despesa', function () {
    $s = agendaScenario();
    $setup = setupData($s);
    $bank = $this->postJson(api($s['org'], '/finance/financial-accounts'), ['kind' => 'bank', 'name' => 'Banco da loja', 'unit_id' => $s['unit']->id, 'account_hint' => '1234'])->assertCreated()->json('data');
    $drawer = collect($setup['financial_accounts'])->firstWhere('kind', 'cash_drawer');
    $base = ['unit_id' => $s['unit']->id, 'occurred_on' => '2027-03-01', 'financial_account_id' => $bank['id']];

    $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'capital_contribution', 'amount_cents' => 100000, 'description' => 'Aporte do sócio'])->assertCreated();
    $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'loan_in', 'amount_cents' => 50000, 'description' => 'Empréstimo do banco'])->assertCreated();
    $this->postJson(api($s['org'], '/finance/ledger/transfer'), ['unit_id' => $s['unit']->id, 'from_account_id' => $bank['id'], 'to_account_id' => $drawer['id'],
        'amount_cents' => 20000, 'occurred_on' => '2027-03-01', 'description' => 'Troco'])->assertCreated();
    expect(sums(ledger($s)))->toBe(['result' => 0, 'cash' => 150000]);

    $pro = $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'pro_labore', 'amount_cents' => 30000, 'description' => 'Pró-labore de março'])->assertCreated()->json('data.ids.0');
    expect(sums(ledger($s)))->toBe(['result' => -30000, 'cash' => 120000]);

    // natureza operacional não é lançada à mão; conta do banco guarda só o final
    $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'sale_service', 'amount_cents' => 100, 'description' => 'Fraude'])->assertStatus(422);
    $this->postJson(api($s['org'], '/finance/financial-accounts'), ['kind' => 'bank', 'name' => 'Outro', 'account_hint' => '123456789'])->assertStatus(422);

    // estorno de manual: uma vez só, com motivo
    $this->postJson(api($s['org'], "/finance/ledger/{$pro}/reverse"), ['reason' => 'Valor errado'])->assertOk();
    $this->postJson(api($s['org'], "/finance/ledger/{$pro}/reverse"), ['reason' => 'De novo'])->assertStatus(409);
    expect(sums(ledger($s)))->toBe(['result' => 0, 'cash' => 150000]);

    $list = $this->getJson(api($s['org'], '/finance/ledger?basis=cash&from=2027-03-01&to=2027-03-01'))->assertOk()->json();
    expect($list['meta']['totals']['cash_label'])->toBe('R$ 1.500,00');
});

it('lançamento é imutável no banco e lançamentos operacionais não são estornados pela tela', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();
    $entry = inOrg($s['org'], fn () => LedgerEntry::query()->first());

    expect(fn () => DB::transaction(fn () => DB::table('ledger_entries')->where('id', $entry->id)->update(['result_cents' => 1])))->toThrow(Exception::class);
    expect(fn () => DB::transaction(fn () => DB::table('ledger_entries')->where('id', $entry->id)->delete()))->toThrow(Exception::class);
    $this->postJson(api($s['org'], "/finance/ledger/{$entry->id}/reverse"), ['reason' => 'Tentativa'])->assertStatus(409)->assertJsonPath('error.code', 'entry_not_manual');
});

it('permissões e isolamento: caixa não lança; outra barbearia não vê nem usa contas alheias', function () {
    $s = agendaScenario();
    $bank = $this->postJson(api($s['org'], '/finance/financial-accounts'), ['kind' => 'bank', 'name' => 'Banco', 'unit_id' => $s['unit']->id])->assertCreated()->json('data');

    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->postJson(api($s['org'], '/finance/ledger'), [
        'unit_id' => $s['unit']->id, 'nature' => 'capital_contribution', 'amount_cents' => 100, 'occurred_on' => '2027-03-01', 'description' => 'Teste',
    ])->assertForbidden();

    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra Barbearia');
    $otherUnit = makeUnit($other);
    $this->actingAs($otherOwner)->postJson(api($other, '/finance/ledger'), [
        'unit_id' => $otherUnit->id, 'nature' => 'capital_contribution', 'amount_cents' => 100, 'occurred_on' => '2027-03-01',
        'description' => 'Conta alheia', 'financial_account_id' => $bank['id'],
    ])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['financial_account_id']]]);
    expect(collect($this->getJson(api($other, '/finance/setup'))->assertOk()->json('data.financial_accounts'))->pluck('id'))->not->toContain($bank['id']);
});

it('reconstrução preenche o histórico anterior sem duplicar o que já foi lançado', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();
    $before = ledger($s);

    // simula dados anteriores à 1.24b: limpa o registro (com a trava de limpeza da organização)
    DB::transaction(function () use ($s) {
        DB::select("select set_config('barbervix.audit_purge_org', ?, true)", [$s['org']->id]);
        DB::table('ledger_entries')->where('organization_id', $s['org']->id)->delete();
    });
    expect(ledger($s))->toBe([]);

    $this->artisan('barbervix:ledger-rebuild')->assertSuccessful();
    $this->artisan('barbervix:ledger-rebuild')->assertSuccessful();
    expect(sums(ledger($s)))->toBe(sums($before))->and(count(ledger($s)))->toBe(count($before));
});
