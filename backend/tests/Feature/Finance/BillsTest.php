<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\ProfessionalAdjustment;
use Carbon\CarbonImmutable;

/** Contas a pagar, gastos fixos e salário (1.23, docs/etapa-1/financeiro.md). Relógio: 01/03/2027 08:00. */
function fixedExpense(array $s, array $extra = []): array
{
    return test()->postJson(api($s['org'], '/finance/recurring'), $extra + [
        'unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => 'Aluguel da loja', 'amount_cents' => 250000, 'due_day' => 10, 'starts_on' => '2027-01',
    ])->assertCreated()->json('data');
}

function bills(array $s, string $view = 'all'): array
{
    return test()->getJson(api($s['org'], "/finance/bills?view={$view}"))->assertOk()->json();
}

it('gasto fixo gera uma conta por mês até o mês corrente, sem duplicar, e marca as vencidas (F10)', function () {
    $s = agendaScenario();
    $fixed = fixedExpense($s);
    expect($fixed['allowed_actions'])->toContain('edit', 'deactivate');

    $list = bills($s);
    expect($list['data'])->toHaveCount(3)
        ->and(collect($list['data'])->pluck('competence')->all())->toBe(['2027-01', '2027-02', '2027-03'])
        ->and(collect($list['data'])->pluck('status_label')->all())->toBe(['Vencida', 'Vencida', 'Em aberto'])
        ->and($list['meta']['summary']['overdue'])->toBe(['count' => 2, 'label' => 'R$ 5.000,00']);
    bills($s);
    $this->artisan('barbervix:finance-recurring')->assertSuccessful();
    expect(inOrg($s['org'], fn () => Bill::query()->count()))->toBe(3);

    // F11: valor novo só nas contas ainda não geradas; desativar para de gerar
    $this->patchJson(api($s['org'], "/finance/recurring/{$fixed['id']}"), ['amount_cents' => 260000, 'active' => false])->assertOk()->assertJsonPath('data.active', false);
    $this->travelTo(CarbonImmutable::parse('2027-04-02 08:00', 'America/Sao_Paulo'));
    expect(bills($s)['data'])->toHaveCount(3);

    $this->postJson(api($s['org'], '/finance/recurring'), [
        'unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => 'Antigo', 'amount_cents' => 100, 'due_day' => 5, 'starts_on' => '2025-01',
    ])->assertStatus(422)->assertJsonPath('error.code', 'start_too_old');
});

it('baixa com dinheiro do caixa vira sangria; desfazer e cancelar pedem motivo (F12–F14)', function () {
    $s = agendaScenario();
    $bill = $this->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'maintenance', 'description' => 'Conserto da cadeira', 'amount_cents' => 4000, 'competence' => '2027-03', 'due_on' => '2027-03-01',
    ])->assertCreated()->json('data');

    $payCash = ['paid_on' => '2027-03-01', 'method' => 'cash_drawer'];
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), $payCash)->assertStatus(409)->assertJsonPath('error.code', 'cash_closed');
    $session = openCash($s, 3000);
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), $payCash)->assertStatus(422)->assertJsonPath('error.code', 'insufficient_cash');
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-02', 'method' => 'pix'])->assertStatus(422)->assertJsonPath('error.code', 'paid_on_out_of_range');

    $this->postJson(api($s['org'], "/cash-sessions/{$session}/movements"), ['kind' => 'supply', 'amount_cents' => 2000, 'reason' => 'Troco'])->assertSuccessful();
    $paid = $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), $payCash)->assertOk()->json('data');
    expect($paid['status'])->toBe('paid')->and($paid['paid'])->toMatchArray(['method' => 'Dinheiro do caixa', 'amount_label' => 'R$ 40,00', 'from_cash' => true])
        ->and($paid['allowed_actions'])->toBe(['unpay']);
    $movements = $this->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.movements');
    expect(collect($movements)->pluck('reason'))->toContain('Conta: Conserto da cadeira');

    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/cancel"), ['reason' => 'Erro'])->assertStatus(409)->assertJsonPath('error.code', 'bill_not_open');
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/unpay"), [])->assertStatus(422);
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/unpay"), ['reason' => 'Pago em duplicidade'])->assertOk()->assertJsonPath('data.status', 'open');
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/cancel"), ['reason' => 'Lançada errada'])->assertOk()->assertJsonPath('data.status_label', 'Cancelada');
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/unpay"), ['reason' => 'x x x'])->assertStatus(409)->assertJsonPath('error.code', 'bill_not_paid');
});

it('salário de Pessoal desconta vales em aberto, que saem do acerto de comissão; sem o valor na auditoria (F15–F17)', function () {
    $s = agendaScenario();
    $joao = joaoUser($s);
    $vale = adjust($s, 'advance', 30000, 'Vale do dia 1');
    $salary = fixedExpense($s, ['category' => 'staff', 'description' => 'Salário João', 'amount_cents' => 150000, 'due_day' => 5, 'starts_on' => '2027-03',
        'membership_id' => membershipOf($joao, $s['org'])->id]);
    $this->postJson(api($s['org'], '/finance/recurring'), ['unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => 'Errado', 'amount_cents' => 1, 'due_day' => 1, 'starts_on' => '2027-03',
        'membership_id' => membershipOf($joao, $s['org'])->id])->assertStatus(422)->assertJsonPath('error.code', 'member_not_in_unit');

    $bill = bills($s)['data'][0];
    expect($bill)->toMatchArray(['salary' => true, 'person' => $joao->name, 'amount_label' => 'R$ 1.500,00']);
    $detail = $this->getJson(api($s['org'], "/finance/bills/{$bill['id']}"))->assertOk()->json('data.deductions');
    expect($detail['available'])->toBeTrue()->and($detail['adjustments'][0])->toMatchArray(['id' => $vale, 'amount_label' => 'R$ 300,00']);

    $paid = $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-01', 'method' => 'pix', 'adjustment_ids' => [$vale]])->assertOk()->json('data.paid');
    expect($paid)->toMatchArray(['amount_label' => 'R$ 1.200,00', 'deductions_label' => 'R$ 300,00']);
    expect(inOrg($s['org'], fn () => ProfessionalAdjustment::query()->find($vale)->status))->toBe('settled');
    // o mesmo vale não pode entrar no acerto de comissão
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/unpay"), ['reason' => 'Refazer'])->assertOk();
    expect(inOrg($s['org'], fn () => ProfessionalAdjustment::query()->find($vale)->status))->toBe('open');

    $this->patchJson(api($s['org'], "/finance/bills/{$bill['id']}"), ['amount_cents' => 20000])->assertOk();
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-01', 'method' => 'pix', 'adjustment_ids' => [$vale]])
        ->assertStatus(422)->assertJsonPath('error.code', 'deductions_exceed_salary');
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-01', 'method' => 'pix', 'adjustment_ids' => [(string) Str::uuid7()]])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_deduction');

    $audit = inOrg($s['org'], fn () => AuditLog::query()->whereIn('action', ['bill.paid', 'recurring.created', 'bill.updated'])->get()->toJson());
    expect($audit)->not->toContain('1.500,00')->not->toContain('1.200,00')->not->toContain('200,00');
});

it('só proprietário e gerente acessam o financeiro; outra barbearia não vê a conta (F1, F2)', function () {
    $s = agendaScenario();
    fixedExpense($s);
    $bill = bills($s)['data'][0]['id'];
    $menu = fn () => collect($this->getJson('/api/v1/me')->json('data.organizations.0.navigation'))->pluck('key')->all();
    expect($menu())->toContain('finance');

    foreach ([SystemRole::Cashier, SystemRole::Professional, SystemRole::Viewer] as $role) {
        $this->actingAs(makeMember($s['org'], $role));
        $this->getJson(api($s['org'], '/finance/bills'))->assertForbidden();
        $this->getJson(api($s['org'], "/finance/bills/{$bill}"))->assertNotFound();
        expect($menu())->not->toContain('finance');
    }
    $this->actingAs(makeMember($s['org'], SystemRole::Manager));
    $this->getJson(api($s['org'], "/finance/bills/{$bill}"))->assertOk()->assertJsonPath('data.allowed_actions', ['edit', 'pay', 'cancel']);

    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');
    makeUnit($other);
    $this->actingAs($otherOwner)->getJson(api($other, "/finance/bills/{$bill}"))->assertNotFound();
});
