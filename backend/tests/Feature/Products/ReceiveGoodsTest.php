<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\StockMovement;

function rgProduct(array $s, string $name, int $cost = 1000): string
{
    return test()->postJson(api($s['org'], '/products'), ['name' => $name, 'price_cents' => 3990, 'cost_cents' => $cost])->assertCreated()->json('data.id');
}

function rgReceive(array $s, array $body)
{
    return test()->postJson(api($s['org'], '/products/receive'), $body + ['unit_id' => $s['unit']->id, 'issued_on' => '2027-03-01']);
}

it('recebe vários produtos da mesma nota, atualiza o custo e cria a conta a pagar da compra', function () {
    $s = agendaScenario();
    $pomada = rgProduct($s, 'Pomada');
    $oleo = rgProduct($s, 'Óleo de barba');

    $res = rgReceive($s, [
        'invoice_number' => '1234',
        'items' => [
            ['product_id' => $pomada, 'quantity' => 10, 'total_cost_cents' => 15000],
            ['product_id' => $oleo, 'quantity' => 4, 'total_cost_cents' => 8000],
        ],
        'bill' => ['amount_cents' => 25000, 'paid_now' => false, 'due_on' => '2027-03-20'],
    ])->assertCreated();

    expect($res->json('data.units'))->toBe(14)
        ->and($res->json('data.total_label'))->toBe('R$ 230,00')
        ->and($res->json('data.message'))->toContain('A pagar');
    $bill = inOrg($s['org'], fn () => Bill::query()->findOrFail($res->json('data.bill.id')));
    // Frete incluso: a conta vale o total da nota, não a soma dos itens; compra de estoque fica fora do resultado.
    expect($bill->amount_cents)->toBe(25000)->and($bill->category)->toBe('stock')->and($bill->status)->toBe(Bill::OPEN)
        ->and($bill->description)->toBe('Compra de mercadoria · nota 1234');
    expect(inOrg($s['org'], fn () => StockMovement::query()->where('kind', StockMovement::ENTRY)->count()))->toBe(2);
    $detail = $this->getJson(api($s['org'], "/products/{$pomada}?unit_id={$s['unit']->id}"))->assertOk();
    expect($detail->json('data.stock.quantity'))->toBe(10)->and($detail->json('data.cost_label'))->toBe('R$ 15,00');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'stock.goods_received')->exists()))->toBeTrue();
});

it('compra paga na hora fica registrada como paga; sem conta, só entra o estoque', function () {
    $s = agendaScenario();
    $p = rgProduct($s, 'Pomada');

    $paid = rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 2, 'total_cost_cents' => 3000]],
        'bill' => ['amount_cents' => 3000, 'paid_now' => true, 'method' => 'pix']])->assertCreated();
    expect($paid->json('data.bill.status'))->toBe('paid')->and($paid->json('data.message'))->toContain('paga');

    rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 3]]])->assertCreated()->assertJsonPath('data.bill', null);
    expect(inOrg($s['org'], fn () => Bill::query()->count()))->toBe(1);
});

it('tudo ou nada: produto repetido, inexistente ou data no futuro não gravam nada', function () {
    $s = agendaScenario();
    $p = rgProduct($s, 'Pomada');

    rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 1], ['product_id' => $p, 'quantity' => 2]]])->assertStatus(422)->assertJsonPath('error.code', 'items_duplicated');
    rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 1], ['product_id' => '01900000-0000-7000-8000-000000000000', 'quantity' => 2]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'product_not_found');
    rgReceive($s, ['issued_on' => '2027-03-02', 'items' => [['product_id' => $p, 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('error.code', 'issued_on_future');
    // Pagar "no dinheiro do caixa" sem caixa aberto falha e desfaz a entrada também.
    rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 5, 'total_cost_cents' => 5000]], 'bill' => ['amount_cents' => 5000, 'paid_now' => true, 'method' => 'cash_drawer']])
        ->assertStatus(409);

    expect(inOrg($s['org'], fn () => StockMovement::query()->count()))->toBe(0)->and(inOrg($s['org'], fn () => Bill::query()->count()))->toBe(0);
});

it('só quem movimenta o estoque recebe mercadoria; a conta exige o financeiro', function () {
    $s = agendaScenario();
    $p = rgProduct($s, 'Pomada');

    $this->actingAs(makeMember($s['org'], SystemRole::Cashier));
    rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 1]]])->assertForbidden();
    $this->actingAs(makeMember($s['org'], SystemRole::Professional));
    rgReceive($s, ['items' => [['product_id' => $p, 'quantity' => 1]]])->assertForbidden();
    expect(inOrg($s['org'], fn () => StockMovement::query()->count()))->toBe(0);
});
