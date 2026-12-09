<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\TabItem;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Entrega 1.16: ficha técnica do serviço, custo do material com números quebrados e margem. */
function supply(array $s, string $name, ?int $cost): TestResponse
{
    return test()->actingAs($s['owner'])->postJson(api($s['org'], '/products'), ['name' => $name, 'usage' => 'supply', 'cost_cents' => $cost]);
}

/** Lâmina (R$ 0,25) e creme de barbear (R$ 20,00) como insumos. */
function blades(array $s): array
{
    return [
        'blade' => supply($s, 'Lâmina', 25)->assertCreated()->json('data.id'),
        'cream' => supply($s, 'Creme de barbear', 2000)->assertCreated()->json('data.id'),
    ];
}

function saveKit(array $s, string $service, array $items): TestResponse
{
    return test()->putJson(api($s['org'], "/services/{$service}/supplies"), ['items' => $items]);
}

it('meia lâmina e creme que rende 40: custo com números quebrados, arredondado uma vez e fechando com os itens (F1–F4, F12)', function () {
    $s = agendaScenario();
    ['blade' => $blade, 'cream' => $cream] = blades($s);

    $data = saveKit($s, $s['corte'], [
        ['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0.5'],
        ['product_id' => $cream, 'mode' => 'yield', 'yield_count' => 40],
    ])->assertOk()->json('data');

    // 0,125 + 0,50 = 0,625 → R$ 0,63; a lâmina leva o centavo do maior resto
    expect($data['total_label'])->toBe('R$ 0,63')
        ->and(array_column($data['items'], 'cost_label'))->toBe(['R$ 0,13', 'R$ 0,50'])
        ->and(array_column($data['items'], 'usage_label'))->toBe(['0,5 por atendimento', 'rende 40 atendimentos'])
        ->and($data['margins'][0])->toMatchArray(['price_label' => 'R$ 45,00', 'margin_label' => 'R$ 44,37', 'margin_percent_label' => '98,6%']);

    // duas meias lâminas somam R$ 0,25 (e não R$ 0,26)
    $other = supply($s, 'Lâmina descartável', 25)->json('data.id');
    $two = saveKit($s, $s['barba'], [
        ['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0.5'],
        ['product_id' => $other, 'mode' => 'quantity', 'quantity' => '0.5'],
    ])->assertOk()->json('data');
    expect($two['total_label'])->toBe('R$ 0,25')->and(array_sum(array_column($two['items'], 'cost_cents')))->toBe(25);

    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'service.supplies_updated')->count()))->toBe(2);

    // quem só vê serviços vê o kit, sem valores (F11)
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    $view = $this->getJson(api($s['org'], "/services/{$s['corte']}/supplies"))->assertOk()->json('data');
    expect($view)->not->toHaveKey('total_label')->and($view['items'][0])->not->toHaveKey('cost_label')->and($view['margins'])->toBe([])
        ->and($view['items'][0]['usage_label'])->toBe('0,5 por atendimento');
    saveKit($s, $s['corte'], [])->assertForbidden();
});

it('valida quantidade, rendimento, produto repetido e insumo sem custo (F2, F5, F8)', function () {
    $s = agendaScenario();
    ['blade' => $blade] = blades($s);

    saveKit($s, $s['corte'], [['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0.0005']])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity', 'error.fields');
    saveKit($s, $s['corte'], [['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0']])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity', 'error.fields');
    saveKit($s, $s['corte'], [['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '100.001']])->assertUnprocessable();
    saveKit($s, $s['corte'], [['product_id' => $blade, 'mode' => 'yield', 'yield_count' => 0]])->assertUnprocessable()->assertJsonValidationErrors('items.0.yield_count', 'error.fields');
    saveKit($s, $s['corte'], [
        ['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '1'],
        ['product_id' => $blade, 'mode' => 'yield', 'yield_count' => 2],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.1.product_id', 'error.fields');
    saveKit($s, $s['corte'], [['product_id' => (string) Str::uuid7(), 'mode' => 'quantity', 'quantity' => '1']])->assertUnprocessable()->assertJsonPath('error.code', 'product_unavailable');
    saveKit($s, $s['corte'], [['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0.025']])->assertOk()->assertJsonPath('data.items.0.quantity', '0,025');

    supply($s, 'Gel', null)->assertUnprocessable()->assertJsonPath('error.code', 'cost_required');
    // insumo não tem preço de venda
    $gel = supply($s, 'Gel', 1500)->assertCreated()->json('data');
    expect($gel)->toMatchArray(['usage' => 'supply', 'usage_label' => 'Insumo', 'price_label' => null, 'for_sale' => false]);
    // produto à venda continua exigindo preço
    $this->postJson(api($s['org'], '/products'), ['name' => 'Pomada'])->assertUnprocessable()->assertJsonValidationErrors('price_cents', 'error.fields');
    $this->patchJson(api($s['org'], "/products/{$gel['id']}"), ['usage' => 'sale'])->assertUnprocessable()->assertJsonPath('error.code', 'price_required');
    $this->patchJson(api($s['org'], "/products/{$gel['id']}"), ['usage' => 'both', 'price_cents' => 3000])->assertOk()->assertJsonPath('data.usage_label', 'Venda e insumo');
});

it('insumo não é vendido na comanda; retirado pelo profissional é material da barbearia (F6, 1.20b R1)', function () {
    $s = agendaScenario();
    ['blade' => $blade] = blades($s);
    $this->postJson(api($s['org'], "/products/{$blade}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => 100])->assertSuccessful();

    $this->postJson(api($s['org'], '/consumptions'), ['unit_id' => $s['unit']->id, 'product_id' => $blade, 'quantity' => 1, 'professional_id' => $s['joao']])
        ->assertCreated()->assertJsonPath('data.charged', false)->assertJsonPath('data.total_label', 'R$ 0,00');
    $search = $this->getJson(api($s['org'], '/consumptions/products?unit_id='.$s['unit']->id.'&q=Lâmina'))->assertOk()->json('data');
    expect(array_column($search, 'name'))->toBe(['Lâmina']);

    $tab = payableTab($s);
    $open = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $tab['version']])->assertOk()->json('data');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/items"), ['version' => $open['version'], 'product_id' => $blade])
        ->assertUnprocessable()->assertJsonPath('error.code', 'product_not_for_sale');
});

it('o custo é congelado no lançamento e o relatório mostra receita, material, comissão e margem (F13–F18)', function () {
    $s = agendaScenario();
    ['blade' => $blade, 'cream' => $cream] = blades($s);
    saveKit($s, $s['corte'], [
        ['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0.5'],
        ['product_id' => $cream, 'mode' => 'yield', 'yield_count' => 40],
    ])->assertOk();

    releasedCommission($s); // corte R$ 45 + barba R$ 35, 40% de comissão; a barba não tem ficha

    $items = inOrg($s['org'], fn () => TabItem::query()->orderBy('position')->get());
    expect($items->pluck('material_cost_cents')->all())->toBe([63, null]);

    // mudar o kit depois não muda o que já foi lançado
    saveKit($s, $s['corte'], [['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '2']])->assertOk();
    expect(inOrg($s['org'], fn () => TabItem::query()->where('service_id', $s['corte'])->value('material_cost_cents')))->toBe(63);

    $report = $this->getJson(api($s['org'], '/reports/service-margins?unit_id='.$s['unit']->id.'&from=2027-03-01&to=2027-03-01'))->assertOk()->json('data');
    expect($report['tab_count'])->toBe(1)
        ->and($report['services'][0])->toMatchArray(['name' => 'Corte', 'quantity' => 1, 'revenue_label' => 'R$ 45,00', 'material_label' => 'R$ 0,63',
            'commission_label' => 'R$ 18,00', 'margin_label' => 'R$ 26,37', 'margin_percent_label' => '58,6%', 'without_sheet' => 0])
        ->and($report['services'][1])->toMatchArray(['name' => 'Barba', 'material_label' => 'R$ 0,00', 'commission_label' => 'R$ 14,00', 'without_sheet' => 1])
        ->and($report['totals'])->toMatchArray(['revenue_label' => 'R$ 80,00', 'material_label' => 'R$ 0,63', 'commission_label' => 'R$ 32,00', 'margin_label' => 'R$ 47,37'])
        ->and($report['warnings'][0])->toContain('1 atendimento(s) sem ficha técnica');

    // período inválido; recepção não acessa
    $this->getJson(api($s['org'], '/reports/service-margins?unit_id='.$s['unit']->id.'&from=2027-03-02&to=2027-03-01'))->assertUnprocessable()->assertJsonPath('error.code', 'invalid_period');
    $this->getJson(api($s['org'], '/reports/service-margins?from=2026-01-01&to=2027-03-01'))->assertUnprocessable();
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier))->getJson(api($s['org'], '/reports/service-margins'))->assertForbidden();
});

it('comanda estornada sai do relatório (F16)', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    $paid = pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => $tab['totals']['total_cents']]])->assertOk()->json('data');
    $url = api($s['org'], '/reports/service-margins?unit_id='.$s['unit']->id);
    expect($this->getJson($url)->json('data.totals.revenue_label'))->toBe('R$ 80,00');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Forma errada'])->assertOk();
    expect($this->getJson($url)->json('data'))->toMatchArray(['tab_count' => 0, 'services' => []]);
});
