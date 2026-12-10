<?php

use App\Domain\Access\SystemRole;

/** Painel, DRE, fluxo de caixa e indicadores (1.25). Relógio: 01/03/2027 08:00 em São Paulo. */
function dreLines(array $s, string $month = '2027-03'): array
{
    return collect(test()->getJson(api($s['org'], "/finance/dre?month={$month}"))->assertOk()->json('data.lines'))->pluck('cents', 'key')->all();
}

it('DRE por competência: movimento bruto, cota-parte, custos, despesas e resultado sem dupla contagem', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/commission-rules'), ['type' => 'percent', 'percent_bp' => 4000, 'valid_from' => '2027-03-01'])->assertCreated();
    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();
    $this->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => 'Aluguel', 'amount_cents' => 3000, 'competence' => '2027-03', 'due_on' => '2027-03-10',
    ])->assertCreated();
    $this->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'stock', 'description' => 'Pomadas', 'amount_cents' => 9999, 'competence' => '2027-03', 'due_on' => '2027-03-10',
    ])->assertCreated();
    $this->postJson(api($s['org'], '/finance/ledger'), ['unit_id' => $s['unit']->id, 'nature' => 'capital_contribution', 'amount_cents' => 50000, 'occurred_on' => '2027-03-01', 'description' => 'Aporte'])->assertCreated();

    $l = dreLines($s);
    expect($l['services'])->toBe(8000)->and($l['gross'])->toBe(8000)->and($l['commissions'])->toBe(-3200)
        ->and($l['occupancy'])->toBe(-3000)->and($l['result'])->toBe(8000 - 3200 - 3000);

    $dre = $this->getJson(api($s['org'], '/finance/dre?month=2027-03'))->json('data');
    expect(collect($dre['warnings'])->pluck('code'))->toContain('services_without_sheet', 'open_bills', 'pending_contracts')
        ->and(collect($dre['outside'])->firstWhere('label', 'Aportes dos sócios')['cents'])->toBe(50000);

    $panel = $this->getJson(api($s['org'], '/finance/dashboard?month=2027-03'))->assertOk()->json('data');
    expect($panel['tabs']['count'])->toBe(1)->and($panel['ticket']['label'])->toBe('R$ 80,00')
        ->and($panel['result']['label'])->toBe('R$ 18,00')->and($panel['margin']['label'])->toBe('22,5%')
        ->and($panel['next_7_days']['payable']['count'])->toBe(0);

    $flow = $this->getJson(api($s['org'], '/finance/cash-flow?month=2027-03'))->assertOk()->json('data');
    expect($flow['in_label'])->toBe('R$ 580,00')->and($flow['closing_cents'])->toBe(58000);

    $ind = $this->getJson(api($s['org'], '/finance/indicators?month=2027-03'))->assertOk()->json('data');
    expect(collect($ind['services'])->pluck('name')->all())->toContain('Corte', 'Barba')
        ->and($ind['professionals'][0]['name'])->toBe('João S.')->and($ind['evolution'])->toHaveCount(12);
});

it('cota-parte de parceiro regular sai do movimento bruto e não é deduzida duas vezes', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/commission-rules'), ['type' => 'percent', 'percent_bp' => 5000, 'valid_from' => '2027-03-01'])->assertCreated();
    $this->postJson(api($s['org'], "/professionals/{$s['joao']}/contracts"), ['kind' => 'partner', 'starts_on' => '2027-01-01', 'union_registered_on' => '2027-01-02'])->assertCreated();
    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();
    $l = dreLines($s);
    expect($l['gross'])->toBe(8000)->and($l['partner_share'])->toBe(-4000)->and($l['own_revenue'])->toBe(4000)
        ->and($l['commissions'])->toBe(0)->and($l['result'])->toBe(4000);
});

it('exporta PDF e CSV com aviso gerencial, neutraliza fórmulas e respeita as unidades acessíveis', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => '=HYPERLINK("x")', 'amount_cents' => 3000, 'competence' => '2027-03', 'due_on' => '2027-03-10',
    ])->assertCreated();
    $pdf = $this->get(api($s['org'], '/finance/dre.pdf?month=2027-03'))->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');
    $csv = $this->get(api($s['org'], '/finance/dre.csv?month=2027-03'))->assertOk()->getContent();
    expect($csv)->toStartWith("\u{FEFF}Conta;Valor (R$)")->toContain('RESULTADO DO MÊS;-30,00')->toContain('Não substitui a escrituração contábil');
    $entries = $this->get(api($s['org'], '/finance/dre.csv?month=2027-03&sheet=entries'))->assertOk()->getContent();
    expect($entries)->toContain("'=HYPERLINK")->not->toContain(';=HYPERLINK');

    $pro = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($pro)->getJson(api($s['org'], '/finance/dre'))->assertForbidden();
    ['org' => $other, 'owner' => $o2] = makeOrganization('Outra');
    makeUnit($other);
    $this->actingAs($o2)->getJson(api($other, "/finance/dre?unit_id={$s['unit']->id}"))->assertNotFound();
});
