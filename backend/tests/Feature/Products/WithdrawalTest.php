<?php

use App\Domain\Access\SystemRole;
use App\Models\ProfessionalConsumption;
use Illuminate\Testing\TestResponse;

/** Entrega 1.20b: categorias, retirada pelo profissional (cobrada ou material da barbearia) e previsão. */
function withdraw(array $s, string $product, int $quantity = 1): TestResponse
{
    return test()->postJson(api($s['org'], '/consumptions'), ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'product_id' => $product, 'quantity' => $quantity]);
}

function stocked(array $s, array $data, int $quantity = 10): string
{
    $id = test()->postJson(api($s['org'], '/products'), $data)->assertCreated()->json('data.id');
    test()->postJson(api($s['org'], "/products/{$id}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => $quantity])->assertCreated();

    return $id;
}

it('barbearia começa com Bar, Loja e Insumo; nome único, desativar e filtrar (C1–C3)', function () {
    $s = agendaScenario();
    $cats = collect($this->getJson(api($s['org'], '/product-categories'))->assertOk()->json('data'));
    expect($cats->pluck('name')->all())->toBe(['Bar', 'Loja', 'Insumo']);
    $bar = $cats->firstWhere('name', 'Bar')['id'];
    $this->postJson(api($s['org'], '/product-categories'), ['name' => ' bar '])->assertStatus(409)->assertJsonPath('error.code', 'category_taken');
    $this->postJson(api($s['org'], '/product-categories'), ['name' => 'Cosméticos'])->assertCreated();

    stocked($s, ['name' => 'Refrigerante', 'price_cents' => 600, 'category_id' => $bar]);
    stocked($s, ['name' => 'Pomada', 'price_cents' => 3990]);
    expect(array_column($this->getJson(api($s['org'], "/products?category={$bar}"))->json('data'), 'name'))->toBe(['Refrigerante'])
        ->and(array_column($this->getJson(api($s['org'], '/products?category=none'))->json('data'), 'name'))->toBe(['Pomada']);

    $this->patchJson(api($s['org'], "/product-categories/{$bar}"), ['status' => 'inactive'])->assertOk();
    $this->postJson(api($s['org'], '/products'), ['name' => 'Água', 'price_cents' => 300, 'category_id' => $bar])->assertStatus(422)->assertJsonPath('error.code', 'category_invalid');
    expect($this->getJson(api($s['org'], '/products?category='.$bar))->json('data.0.category.name'))->toBe('Bar'); // continua nela

    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    $this->getJson(api($s['org'], '/product-categories'))->assertOk();
    $this->postJson(api($s['org'], '/product-categories'), ['name' => 'Outra'])->assertForbidden();
});

it('retirada segue o produto: bar é cobrado, insumo é material da barbearia sem valor e fora do acerto (R1–R4)', function () {
    $s = agendaScenario();
    $soda = stocked($s, ['name' => 'Refrigerante', 'price_cents' => 600, 'cost_cents' => 250]);
    $blades = stocked($s, ['name' => 'Lâmina', 'usage' => 'supply', 'cost_cents' => 25], 200);
    expect($this->getJson(api($s['org'], "/products/{$blades}"))->json('data.staff_withdrawal'))->toBe('free');

    withdraw($s, $soda, 2)->assertCreated()->assertJsonPath('data.total_label', 'R$ 12,00')->assertJsonPath('data.charged', true);
    withdraw($s, $blades, 100)->assertUnprocessable(); // limite de 10 por lançamento (1.15)
    withdraw($s, $blades, 10)->assertCreated()->assertJsonPath('data.total_label', 'R$ 0,00')->assertJsonPath('data.charged_label', 'Material da barbearia');
    expect($this->getJson(api($s['org'], "/products/{$blades}?unit_id={$s['unit']->id}"))->json('data.stock.quantity'))->toBe(190);

    $free = inOrg($s['org'], fn () => ProfessionalConsumption::query()->where('charged', false)->sole());
    expect($free->total_cents)->toBe(0);
    $preview = $this->getJson(api($s['org'], '/commission-payouts/preview?'.http_build_query(['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'until' => '2027-03-01'])))->assertOk();
    expect($preview->json('data'))->toMatchArray(['consumption_count' => 1, 'consumption_cents' => 1200]); // R4: só o refrigerante

    // insumo configurado para cobrar: preço pelo custo; sem custo não cobra
    $this->patchJson(api($s['org'], "/products/{$blades}"), ['staff_withdrawal' => 'charged'])->assertOk();
    withdraw($s, $blades, 4)->assertCreated()->assertJsonPath('data.total_label', 'R$ 1,00');
    $gel = stocked($s, ['name' => 'Gel', 'price_cents' => 2000, 'staff_withdrawal' => 'free']);
    withdraw($s, $gel)->assertCreated()->assertJsonPath('data.charged', false);
});

it('previsão: ritmo de saída, quanto dura, filtro Repor e conferência por profissional pelo kit (P1–P3)', function () {
    $s = agendaScenario();
    $blades = stocked($s, ['name' => 'Lâmina', 'usage' => 'supply', 'cost_cents' => 25], 40);
    stocked($s, ['name' => 'Pomada', 'price_cents' => 3990], 50);
    $this->putJson(api($s['org'], "/services/{$s['corte']}/supplies"), ['items' => [['product_id' => $blades, 'mode' => 'quantity', 'quantity' => '0.5']]])->assertOk();
    releasedCommission($s); // comanda paga com Corte + Barba do João
    withdraw($s, $blades, 10)->assertCreated();
    withdraw($s, $blades, 10)->assertCreated();
    withdraw($s, $blades, 10)->assertCreated();

    $d = $this->getJson(api($s['org'], "/products/{$blades}?unit_id={$s['unit']->id}"))->json('data');
    // saiu 30 em 30 dias = 1 por dia; saldo 10 → dura 10 dias
    expect($d['forecast'])->toMatchArray(['out' => 30, 'per_day_label' => '1,0 por dia', 'days_left' => 10, 'restock' => false])
        ->and($d['withdrawals'])->toBe([['professional' => 'João S.', 'withdrawn' => 30, 'expected_label' => '0,5', 'difference_label' => '+29,5', 'over' => true]]);

    withdraw($s, $blades, 5)->assertCreated(); // saldo 5, ritmo 35/30 → 4 dias
    expect($this->getJson(api($s['org'], "/products/{$blades}?unit_id={$s['unit']->id}"))->json('data.forecast.restock'))->toBeTrue()
        ->and(array_column($this->getJson(api($s['org'], '/products?restock=1&unit_id='.$s['unit']->id))->json('data'), 'name'))->toBe(['Lâmina']);

    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    expect($this->getJson(api($s['org'], "/products/{$blades}?unit_id={$s['unit']->id}"))->json('data'))->not->toHaveKeys(['forecast', 'withdrawals']);
});
