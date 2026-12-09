<?php

use App\Domain\Access\SystemRole;
use App\Models\CommissionEntry;
use App\Models\StockMovement;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function product(array $s, array $data = []): TestResponse
{
    return test()->postJson(api($s['org'], '/products'), $data + ['name' => 'Pomada Matte', 'price_cents' => 3990, 'cost_cents' => 1800]);
}

function moveStock(array $s, string $product, string $kind, int $quantity, array $extra = []): TestResponse
{
    return test()->postJson(api($s['org'], "/products/{$product}/stock"), ['unit_id' => $s['unit']->id, 'kind' => $kind, 'quantity' => $quantity] + $extra);
}

/** Comanda aberta de um encaixe com João. */
function openTab(array $s, string $name = 'Pedro'): array
{
    at('09:00');
    $visit = walkIn($s['org'], $s['unit']->id, $name, $s['joao']);
    expect(collect(test()->getJson(api($s['org'], '/queue'))->json('data.waiting'))->firstWhere('id', $visit)['can_open_tab'])->toBeTrue();

    return test()->postJson(api($s['org'], '/tabs'), ['visit_id' => $visit])->assertCreated()->json('data');
}

function sell(array $s, array $tab, string $product, int $quantity = 1, ?string $id = null): TestResponse
{
    return test()->postJson(api($s['org'], "/tabs/{$tab['id']}/items"), array_filter([
        'version' => $tab['version'], 'product_id' => $product, 'quantity' => $quantity, 'id' => $id,
    ]));
}

function balance(array $s, string $product): int
{
    return test()->getJson(api($s['org'], "/products/{$product}?unit_id={$s['unit']->id}"))->assertOk()->json('data.stock.quantity');
}

it('cadastra com nome e código únicos, confere o dígito do EAN e trata UPC-A e EAN-13 como o mesmo código', function () {
    $s = agendaScenario();
    $id = product($s, ['barcode' => '012345678905'])->assertCreated()->json('data.id'); // UPC-A
    product($s, ['name' => 'pomada matte', 'barcode' => null])->assertStatus(409)->assertJsonPath('error.code', 'product_taken');
    product($s, ['name' => 'Óleo', 'barcode' => '0012345678905'])->assertStatus(409) // mesmo produto em EAN-13
        ->assertJsonPath('error.code', 'barcode_taken')->assertJsonPath('error.details.product.name', 'Pomada Matte');
    product($s, ['name' => 'Óleo', 'barcode' => '7891234567890'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_barcode');
    product($s, ['name' => 'Óleo', 'barcode' => 'com espaço'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_barcode');
    product($s, ['name' => 'Óleo', 'barcode' => '7891234567895'])->assertCreated();
    product($s, ['name' => 'Shampoo', 'barcode' => 'BVX-SHAMPOO-01'])->assertCreated(); // código interno (QR/Code 128)

    expect($this->getJson(api($s['org'], '/products?code=0012345678905'))->assertOk()->json('meta.exact_id'))->toBe($id)
        ->and($this->getJson(api($s['org'], '/products?q=012345678905'))->json('data.0.id'))->toBe($id)
        ->and(array_column($this->getJson(api($s['org'], '/products?q=ÓLE'))->json('data'), 'name'))->toBe(['Óleo'])
        ->and($this->getJson(api($s['org'], '/products?code=999'))->json('data'))->toBe([]);

    $this->patchJson(api($s['org'], "/products/{$id}"), ['price_cents' => 4290, 'status' => 'inactive'])->assertOk();
    expect($this->getJson(api($s['org'], '/products'))->json('data.*.name'))->toBe(['Óleo', 'Shampoo'])
        ->and($this->getJson(api($s['org'], '/products?status=all'))->json('data.*.name'))->toContain('Pomada Matte');
    expect($this->getJson(api($s['org'], '/audit-logs?category=products'))->assertOk()->json('data.0.title'))->toBe('Produto alterado');
});

it('só a gerência cadastra e mexe no estoque; a recepção vê produto sem custo', function () {
    $s = agendaScenario();
    $id = product($s)->assertCreated()->json('data.id');
    $reception = makeMember($s['org'], SystemRole::Cashier);
    $professional = makeMember($s['org'], SystemRole::Professional);

    $this->actingAs($reception);
    product($s, ['name' => 'Outro'])->assertForbidden();
    moveStock($s, $id, 'entry', 5)->assertForbidden();
    $list = $this->getJson(api($s['org'], '/products'))->assertOk();
    expect($list->json('data.0'))->not->toHaveKey('cost_cents')->and($list->json('meta.allowed_actions'))->toBe(['staff_consumption']); // recepção lança consumo da equipe (1.15), mas não cadastra
    $this->actingAs($professional)->getJson(api($s['org'], '/products'))->assertForbidden();
    $this->actingAs($s['owner'])->getJson(api($s['org'], '/products'))->assertJsonPath('data.0.cost_label', 'R$ 18,00');
});

it('entrada, contagem e perda geram movimentações com saldo; não há estoque negativo', function () {
    $s = agendaScenario();
    $id = product($s)->assertCreated()->json('data.id');
    moveStock($s, $id, 'entry', 10, ['unit_cost_cents' => 1750, 'reason' => 'NF 123'])->assertCreated();
    moveStock($s, $id, 'loss', 11, ['reason' => 'Avaria'])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock')->assertJsonPath('error.details.available', 10);
    moveStock($s, $id, 'loss', 2)->assertStatus(422); // motivo obrigatório
    moveStock($s, $id, 'loss', 2, ['reason' => 'Usada no atendimento'])->assertCreated();
    moveStock($s, $id, 'count', 8, ['reason' => 'Inventário'])->assertStatus(409)->assertJsonPath('error.code', 'no_change');
    $detail = moveStock($s, $id, 'count', 6, ['reason' => 'Inventário de março'])->assertCreated()->json('data');
    expect($detail['stock']['quantity'])->toBe(6)
        ->and(array_map(fn ($m) => [$m['kind'], $m['quantity'], $m['balance_after']], $detail['movements']))
        ->toBe([['count', -2, 6], ['loss', -2, 8], ['entry', 10, 10]])
        ->and($detail['movements'][2]['cost_label'])->toBe('R$ 17,50');

    $this->putJson(api($s['org'], "/products/{$id}/minimum"), ['unit_id' => $s['unit']->id, 'min_quantity' => 6])->assertOk()
        ->assertJsonPath('data.stock.level_label', 'Estoque baixo');
    expect($this->getJson(api($s['org'], '/products?low=1'))->json('data.*.id'))->toBe([$id]);
});

it('vender na comanda baixa o estoque; sem saldo ou inativo é recusado; repetir não baixa duas vezes', function () {
    $s = agendaScenario();
    $id = product($s)->assertCreated()->json('data.id');
    moveStock($s, $id, 'entry', 3)->assertCreated();
    $tab = openTab($s);

    sell($s, $tab, $id, 4)->assertStatus(409)->assertJsonPath('error.code', 'insufficient_stock');
    $tab = $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data');
    $itemId = (string) Str::uuid7();
    $after = sell($s, $tab, $id, 2, $itemId)->assertCreated()->json('data');
    sell($s, $tab, $id, 2, $itemId)->assertCreated(); // repetição (M20): versão antiga, mesmo id
    expect(balance($s, $id))->toBe(1)
        ->and($after['items'][0])->toMatchArray(['kind' => 'product', 'kind_label' => 'Produto', 'name' => 'Pomada Matte', 'quantity' => 2, 'final_cents' => 7980])
        ->and($after['totals']['total_cents'])->toBe(7980);

    $search = $this->getJson(api($s['org'], "/tabs/{$tab['id']}/products?code=".''))->assertOk()->json('data');
    expect($search[0])->toMatchArray(['id' => $id])->and($search[0]['stock']['quantity'])->toBe(1)->and($search[0])->not->toHaveKey('cost_cents');

    $this->patchJson(api($s['org'], "/products/{$id}"), ['status' => 'inactive'])->assertOk();
    sell($s, $after, $id)->assertStatus(422)->assertJsonPath('error.code', 'product_unavailable');
});

it('remover o item e cancelar a comanda devolvem ao estoque; estornar o pagamento não', function () {
    $s = agendaScenario();
    $id = product($s)->assertCreated()->json('data.id');
    moveStock($s, $id, 'entry', 5)->assertCreated();

    $tab = sell($s, openTab($s), $id, 2)->assertCreated()->json('data');
    $tab = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/items/{$tab['items'][0]['id']}/remove"), ['version' => $tab['version']])->assertOk()->json('data');
    expect(balance($s, $id))->toBe(5);

    $tab = sell($s, $tab, $id, 3)->assertCreated()->json('data');
    expect(balance($s, $id))->toBe(2);
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/cancel"), ['version' => $tab['version'], 'reason' => 'Cliente desistiu'])->assertOk();
    expect(balance($s, $id))->toBe(5);

    $kinds = inOrg($s['org'], fn () => StockMovement::query()->orderBy('created_at')->orderBy('id')->pluck('kind')->all());
    expect($kinds)->toBe(['entry', 'sale', 'sale_return', 'sale', 'sale_return']);

    // Pago e estornado: o item continua na comanda e o estoque não volta.
    $paid = sell($s, openTab($s, 'Lucas'), $id, 1)->assertCreated()->json('data');
    $paid = $this->postJson(api($s['org'], "/tabs/{$paid['id']}/close"), ['version' => $paid['version']])->assertOk()->json('data');
    openCash($s);
    $paid = pay($s, $paid, [['method_id' => methods($s)['pix'], 'amount_cents' => 3990]])->assertOk()->json('data');
    $this->postJson(api($s['org'], "/tabs/{$paid['id']}/refund"), ['version' => $paid['version'], 'request_id' => (string) Str::uuid7(), 'reason' => 'Forma errada'])->assertOk();
    expect(balance($s, $id))->toBe(4);
});

it('produto entra no total e no recibo, mas não gera comissão', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/commission-rules'), ['type' => 'percent', 'percent_bp' => 4000, 'valid_from' => '2027-03-01'])->assertCreated();
    $id = product($s)->assertCreated()->json('data.id');
    moveStock($s, $id, 'entry', 2)->assertCreated();
    $tab = openTab($s);
    $tab = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/items"), ['version' => $tab['version'], 'service_id' => $s['corte'], 'professional_id' => $s['joao']])->assertCreated()->json('data');
    $tab = sell($s, $tab, $id)->assertCreated()->json('data');
    $tab = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/close"), ['version' => $tab['version']])->assertOk()->json('data');
    expect($tab['totals']['total_cents'])->toBe(8490);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8490]])->assertOk();

    $entries = inOrg($s['org'], fn () => CommissionEntry::query()->get(['item_name', 'amount_cents'])->toArray());
    expect($entries)->toBe([['item_name' => 'Corte', 'amount_cents' => 1800]]);
    $receipt = $this->getJson(api($s['org'], "/tabs/{$tab['id']}/receipt"))->assertOk()->json('data.items');
    expect(array_column($receipt, 'name'))->toBe(['Corte', 'Pomada Matte']);
});

it('produto e estoque de outra barbearia não são vistos nem alterados', function () {
    $s = agendaScenario();
    $id = product($s)->assertCreated()->json('data.id');
    ['org' => $other, 'owner' => $intruder] = makeOrganization('Outra');
    makeUnit($other);
    $this->actingAs($intruder);
    $this->getJson(api($other, "/products/{$id}"))->assertNotFound();
    $this->patchJson(api($other, "/products/{$id}"), ['price_cents' => 1])->assertNotFound();
    $this->postJson(api($other, "/products/{$id}/stock"), ['unit_id' => $s['unit']->id, 'kind' => 'entry', 'quantity' => 5])->assertNotFound();
    $this->getJson(api($s['org'], "/products/{$id}"))->assertNotFound(); // não é membro da outra barbearia
    $this->actingAs($s['owner']);
    expect(balance($s, $id))->toBe(0)->and($this->getJson(api($s['org'], "/products/{$id}"))->json('data.price_cents'))->toBe(3990);
});

it('o profissional vende produto na própria comanda (E9), com baixa do estoque, e não lança na comanda de outro', function () {
    $s = agendaScenario();
    $this->actingAs($s['owner']);
    $id = product($s)->assertCreated()->json('data.id');
    moveStock($s, $id, 'entry', 3)->assertCreated();
    $ana = professionalWith($s['org'], 'Ana R.', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $ana, $s['unit']->id, [['09:00', '18:00']], []);
    $started = function (string $name, string $professional) use ($s): array {
        $visit = walkIn($s['org'], $s['unit']->id, $name, $professional);
        callNext($s['org'], $s['unit']->id, $professional)->assertOk();
        test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'start'])->assertOk();

        return test()->postJson(api($s['org'], '/tabs'), ['visit_id' => $visit])->json('data') ?? [];
    };
    at('09:00');
    $own = $started('Pedro', $s['joao']);
    $other = $started('Rui', $ana);
    expect($own['id'] ?? null)->toBeString()->and($other['id'] ?? null)->toBeString()->not->toBe($own['id']);

    $joao = joaoUser($s);
    $this->actingAs($joao);
    $tab = $this->getJson(api($s['org'], "/tabs/{$own['id']}"))->assertOk()->json('data');
    expect($tab['allowed_actions'])->toContain('add_item');
    expect($this->getJson(api($s['org'], "/tabs/{$own['id']}/products?q=pomada"))->assertOk()->json('data.0.id'))->toBe($id);
    sell($s, $tab, $id, 2)->assertCreated();
    $this->getJson(api($s['org'], "/tabs/{$other['id']}"))->assertNotFound();
    sell($s, $other, $id)->assertNotFound();

    $this->actingAs($s['owner']);
    expect(balance($s, $id))->toBe(1);
});
