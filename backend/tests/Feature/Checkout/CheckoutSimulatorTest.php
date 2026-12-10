<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\CheckoutAttempt;
use App\Models\Payment;

/** Cobrança externa 1.33a: só o SIMULADOR. A baixa vem da consulta do backend, nunca do navegador. */
beforeEach(fn () => config(['checkout.simulator' => true]));

function checkoutStart(array $s, array $tab, string $channel = 'pix'): array
{
    return test()->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout"), ['version' => $tab['version'], 'channel' => $channel, 'method_id' => methods($s)['pix']])
        ->assertCreated()->json('data');
}

it('cobra pelo simulador e só baixa a comanda quando o backend consulta a aprovação', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    expect($this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data.allowed_actions'))->toContain('external_checkout');
    $a = checkoutStart($s, $tab);
    expect($a)->toMatchArray(['status' => 'pending', 'simulated' => true, 'amount_label' => 'R$ 80,00'])->and($a['external_id'])->toStartWith('SIM-');

    // enquanto pendente: sem segunda cobrança, sem pagamento manual, sem reabrir
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout"), ['version' => $tab['version'], 'channel' => 'pix', 'method_id' => methods($s)['pix']])
        ->assertStatus(409)->assertJsonPath('error.code', 'checkout_in_progress');
    pay($s, $tab, [['method_id' => methods($s)['cash'], 'amount_cents' => 8000]])->assertStatus(409)->assertJsonPath('error.code', 'checkout_in_progress');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $tab['version']])->assertStatus(409)->assertJsonPath('error.code', 'checkout_in_progress');

    // consultar sem pagamento: continua pendente
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertOk()->assertJsonPath('data.status', 'pending');
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/simulate"), ['outcome' => 'approve'])->assertOk();
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertJsonPath('data.status', 'closed'); // simular não paga nada sozinho
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertOk()->assertJsonPath('data.status', 'approved');

    $paid = $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data');
    expect($paid['status'])->toBe('paid')
        ->and(inOrg($s['org'], fn () => Payment::query()->where('tab_id', $tab['id'])->count()))->toBe(1)
        ->and(inOrg($s['org'], fn () => Payment::query()->where('tab_id', $tab['id'])->value('reference')))->toStartWith('SIM-')
        ->and(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'checkout.approved')->count()))->toBe(1);
});

it('recusa, cancela e expira sem baixar; depois o caixa manual volta a funcionar', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    $a = checkoutStart($s, $tab);
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/simulate"), ['outcome' => 'reject'])->assertOk();
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertJsonPath('data.status', 'rejected');

    $b = checkoutStart($s, $tab, 'point');
    $this->postJson(api($s['org'], "/checkout-attempts/{$b['id']}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');

    $c = checkoutStart($s, $tab);
    $this->travel(11)->minutes();
    $this->postJson(api($s['org'], "/checkout-attempts/{$c['id']}/refresh"))->assertJsonPath('data.status', 'expired');
    // aprovação depois de expirar não vale (ordem cancelada no provedor)
    $this->postJson(api($s['org'], "/checkout-attempts/{$c['id']}/simulate"), ['outcome' => 'approve'])->assertOk();
    $this->postJson(api($s['org'], "/checkout-attempts/{$c['id']}/refresh"))->assertJsonPath('data.status', 'expired');

    pay($s, $tab, [['method_id' => methods($s)['cash'], 'amount_cents' => 8000]])->assertOk();
});

it('pago no provedor depois de pedir cancelamento: vale a confirmação, sem duplicar', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    openCash($s);
    $a = checkoutStart($s, $tab);
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/simulate"), ['outcome' => 'approve'])->assertOk();
    $r = $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/cancel"))->assertOk();
    expect($r->json('data.reason'))->toBeNull()->and($r->json('data.status'))->toBe('approved');
    expect(inOrg($s['org'], fn () => Payment::query()->where('tab_id', $tab['id'])->count()))->toBe(1);
});

it('valida canal e forma, exige caixa aberto e permissão; desligado não existe', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout"), ['version' => $tab['version'], 'channel' => 'pix', 'method_id' => methods($s)['pix']])
        ->assertStatus(409)->assertJsonPath('error.code', 'cash_closed');
    openCash($s);
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout"), ['version' => $tab['version'], 'channel' => 'pix', 'method_id' => methods($s)['cash']])
        ->assertStatus(422)->assertJsonPath('error.code', 'checkout_method_invalid');
    $pro = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($pro)->getJson(api($s['org'], "/tabs/{$tab['id']}/checkout"))->assertNotFound();

    config(['checkout.simulator' => false]);
    $this->actingAs($s['owner'])->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertOk()->json('data.allowed_actions');
    expect($this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data.allowed_actions'))->not->toContain('external_checkout');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout"), ['version' => $tab['version'], 'channel' => 'pix', 'method_id' => methods($s)['pix']])
        ->assertStatus(503)->assertJsonPath('error.code', 'checkout_unavailable');
    expect(inOrg($s['org'], fn () => CheckoutAttempt::query()->where('status', 'pending')->count()))->toBe(0);
});
