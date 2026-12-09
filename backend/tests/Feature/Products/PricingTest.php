<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Product;
use Illuminate\Testing\TestResponse;

/** Entrega 1.20: custo por embalagem, preço pela margem, regras da equipe e reajuste em lote. */
function packageEntry(array $s, string $product, int $count, int $units, ?int $cost, array $extra = []): TestResponse
{
    return test()->postJson(api($s['org'], "/products/{$product}/stock"), $extra + [
        'unit_id' => $s['unit']->id, 'kind' => 'entry', 'package_count' => $count, 'package_units' => $units, 'package_cost_cents' => $cost,
    ]);
}

it('caixa com 100 lâminas: entra em unidades, custo unitário calculado e o kit do serviço acompanha (R1–R4)', function () {
    $s = agendaScenario();
    $blade = test()->postJson(api($s['org'], '/products'), ['name' => 'Lâmina', 'usage' => 'supply', 'cost_cents' => 25])->assertCreated()->json('data.id');
    $this->putJson(api($s['org'], "/services/{$s['corte']}/supplies"), ['items' => [['product_id' => $blade, 'mode' => 'quantity', 'quantity' => '0.5']]])->assertOk();

    $d = packageEntry($s, $blade, 2, 100, 1890, ['package_label' => 'Caixa'])->assertCreated()->json('data');
    expect($d['stock']['quantity'])->toBe(200)
        ->and($d['cost_label'])->toBe('R$ 0,19') // 18,90 ÷ 100
        ->and($d['package_units'])->toBe(100)->and($d['package_label'])->toBe('Caixa')
        ->and($d['movements'][0]['package_label'])->toBe('2 × 100 un.')
        ->and($d['cost_history'][0])->toMatchArray(['unit_cost_label' => 'R$ 0,19', 'package_label' => '2 × 100 un. a R$ 18,90', 'variation_label' => null]);

    // nova caixa mais cara: custo e histórico com variação
    $d = packageEntry($s, $blade, 1, 100, 2200)->assertCreated()->json('data');
    expect($d['cost_label'])->toBe('R$ 0,22')->and($d['cost_history'][0]['variation_label'])->toBe('+15,8%')->and($d['cost_history'])->toHaveCount(2);
    expect($this->getJson(api($s['org'], "/services/{$s['corte']}/supplies"))->json('data.total_label'))->toBe('R$ 0,11'); // meia lâmina de 0,22

    $audit = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'product.cost_updated')->orderByDesc('created_at')->orderByDesc('id')->first());
    expect($audit->new_values)->toMatchArray(['cost' => 'R$ 0,22', 'variation' => '+15,8%']);

    // entrada sem custo não mexe no custo; unidades e embalagem juntas é inválido
    packageEntry($s, $blade, 1, 100, null)->assertCreated()->assertJsonPath('data.cost_label', 'R$ 0,22');
    packageEntry($s, $blade, 1, 100, 100, ['quantity' => 5])->assertUnprocessable();
    packageEntry($s, $blade, 999, 10000, 100)->assertStatus(422)->assertJsonPath('error.code', 'stock_limit');
});

it('reposição pelo valor total: bipa, informa unidades e o total pago; o servidor calcula o custo unitário', function () {
    $s = agendaScenario();
    $id = pricedProduct($s, ['name' => 'Pomada', 'price_cents' => 4000, 'cost_cents' => 1500])->json('data.id');
    $d = $this->postJson(api($s['org'], "/products/{$id}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => 12, 'total_cost_cents' => 19990])
        ->assertCreated()->json('data');
    expect($d['stock']['quantity'])->toBe(12)->and($d['cost_label'])->toBe('R$ 16,66') // 199,90 ÷ 12 = 16,658
        ->and($d['cost_history'][0])->toMatchArray(['package_label' => '12 un. por R$ 199,90', 'variation_label' => null])
        ->and($d['package_units'])->toBeNull(); // valor total não vira embalagem sugerida
    $this->postJson(api($s['org'], "/products/{$id}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => 1, 'total_cost_cents' => 100, 'unit_cost_cents' => 100])->assertUnprocessable();
});

it('produto pela margem: preço calculado, arredondado para cima e atualizado a cada reposição (R6–R8)', function () {
    $s = agendaScenario();
    pricedProduct($s, ['name' => 'Pomada', 'pricing' => 'markup', 'cost_cents' => null, 'price_cents' => 100])->assertStatus(422)->assertJsonPath('error.code', 'cost_required');
    $id = pricedProduct($s, ['name' => 'Pomada', 'pricing' => 'markup', 'markup_percent' => 80, 'cost_cents' => 1234, 'price_cents' => 1])->assertCreated()->json('data.id');
    $p = $this->getJson(api($s['org'], "/products/{$id}"))->json('data');
    expect($p['price_label'])->toBe('R$ 22,30') // 12,34 × 1,8 = 22,212 → para cima em R$ 0,10
        ->and($p['margin']['markup_label'])->toBe('80,7% sobre o custo')->and($p['pricing_label'])->toBe('Pela margem');

    packageEntry($s, $id, 1, 6, 9000)->assertCreated()->assertJsonPath('data.price_label', 'R$ 27,00'); // 15,00 × 1,8
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'product.price_recalculated')->count()))->toBe(1);

    $sug = $this->postJson(api($s['org'], '/products/price-suggestion'), ['cost_cents' => 1000, 'price_cents' => 900])->assertOk()->json('data');
    expect($sug)->toMatchArray(['suggested_label' => 'R$ 20,00', 'markup_percent' => 100, 'below_cost' => true]);

    // quem não vê custo não usa a sugestão nem as regras
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    $this->postJson(api($s['org'], '/products/price-suggestion'), ['cost_cents' => 1000])->assertForbidden();
    $this->getJson(api($s['org'], '/products/pricing'))->assertForbidden();
    expect($this->getJson(api($s['org'], "/products/{$id}"))->json('data'))->not->toHaveKeys(['cost_history', 'margin', 'cost_label']);
});

it('preço da equipe pela regra da barbearia: custo, custo + margem mínima, nunca acima da venda; valor fixo prevalece (R9)', function () {
    $s = agendaScenario();
    $soda = pricedProduct($s, ['name' => 'Refrigerante', 'price_cents' => 600, 'cost_cents' => 250])->json('data.id'); // venda 6,00, custo 2,50
    stockUp($s, $soda);
    $fixed = soda2($s);
    $this->patchJson(api($s['org'], '/products/pricing'), ['staff_rule' => 'cost_plus', 'staff_markup_percent' => 10, 'rounding' => 'cents'])->assertOk()
        ->assertJsonPath('data.staff_rule', 'cost_plus');
    expect($this->getJson(api($s['org'], "/products/{$soda}"))->json('data'))->toMatchArray(['staff_price_label' => 'R$ 2,75', 'staff_price_source' => 'Custo + 10%']);

    $this->patchJson(api($s['org'], '/products/pricing'), ['staff_rule' => 'cost'])->assertOk();
    staffConsume($s, $soda, 2, ['professional_id' => $s['joao']])->assertCreated()->assertJsonPath('data.total_label', 'R$ 5,00');
    staffConsume($s, $fixed, 1, ['professional_id' => $s['joao']])->assertCreated()->assertJsonPath('data.total_label', 'R$ 1,00');

    $this->patchJson(api($s['org'], '/products/pricing'), ['staff_rule' => 'cost_plus', 'staff_markup_percent' => 500])->assertOk();
    expect($this->getJson(api($s['org'], "/products/{$soda}"))->json('data.staff_price_label'))->toBe('R$ 6,00'); // teto: venda
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'pricing.updated')->count()))->toBe(3);
    $this->patchJson(api($s['org'], '/products/pricing'), ['staff_rule' => 'free'])->assertUnprocessable();
});

it('reajuste em lote: prévia, aplicação conferida e recusa se algo mudou (R11–R14)', function () {
    $s = agendaScenario();
    $a = pricedProduct($s, ['name' => 'Óleo', 'price_cents' => 3000, 'cost_cents' => 1000])->json('data.id');
    $b = pricedProduct($s, ['name' => 'Shampoo', 'price_cents' => 2500, 'cost_cents' => null])->json('data.id');
    pricedProduct($s, ['name' => 'Gel', 'price_cents' => 2000, 'cost_cents' => 1000]);

    $rule = ['scope' => 'all', 'mode' => 'markup', 'markup' => 'default', 'rounding' => 'real'];
    $pre = $this->postJson(api($s['org'], '/products/reprice/preview'), $rule)->assertOk()->json('data');
    expect(array_column($pre['items'], 'name'))->toBe(['Óleo'])  // 10,00 × 2 = 20,00
        ->and($pre['items'][0])->toMatchArray(['old_label' => 'R$ 30,00', 'new_label' => 'R$ 20,00', 'change_label' => '-33,3%'])
        ->and(collect($pre['skipped'])->pluck('reason', 'name')->all())->toBe(['Gel' => 'Já está nesse preço.', 'Shampoo' => 'Sem custo cadastrado.']);

    // mudou o custo depois da prévia: recusa
    $this->patchJson(api($s['org'], "/products/{$a}"), ['cost_cents' => 1100])->assertOk();
    $this->postJson(api($s['org'], '/products/reprice'), $rule + ['preview_id' => $pre['preview_id']])->assertStatus(409)->assertJsonPath('error.code', 'preview_outdated');

    $percent = ['scope' => 'all', 'mode' => 'percent', 'percent' => 10, 'rounding' => 'fifty_cents'];
    $pre = $this->postJson(api($s['org'], '/products/reprice/preview'), $percent)->assertOk()->json('data');
    $this->postJson(api($s['org'], '/products/reprice'), $percent + ['preview_id' => $pre['preview_id']])->assertOk()->assertJsonPath('data.count', 3);
    expect(inOrg($s['org'], fn () => Product::query()->orderBy('name')->pluck('price_cents', 'name')->all()))
        ->toBe(['Gel' => 2200, 'Shampoo' => 2750, 'Óleo' => 3300]);
    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'product.prices_adjusted')->sole());
    expect($log->new_values['count'])->toBe(3)->and($log->new_values['prices'])->toContain('Óleo: R$ 30,00 → R$ 33,00');

    $this->postJson(api($s['org'], '/products/reprice/preview'), ['scope' => 'all', 'mode' => 'percent', 'percent' => 500, 'rounding' => 'real'])->assertUnprocessable();
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    $this->postJson(api($s['org'], '/products/reprice/preview'), $percent)->assertForbidden();
    $this->getJson(api($s['org'], "/products/{$b}"))->assertOk()->assertJsonPath('data.price_label', 'R$ 27,50');
});

function pricedProduct(array $s, array $data): TestResponse
{
    return test()->postJson(api($s['org'], '/products'), $data);
}

function stockUp(array $s, string $id): void
{
    test()->postJson(api($s['org'], "/products/{$id}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => 5])->assertSuccessful();
}

function soda2(array $s): string
{
    $id = pricedProduct($s, ['name' => 'Água', 'price_cents' => 300, 'cost_cents' => 120, 'staff_price_cents' => 100])->assertCreated()->json('data.id');
    stockUp($s, $id);

    return $id;
}

function staffConsume(array $s, string $product, int $quantity, array $extra): TestResponse
{
    return test()->postJson(api($s['org'], '/consumptions'), $extra + ['unit_id' => $s['unit']->id, 'product_id' => $product, 'quantity' => $quantity]);
}
