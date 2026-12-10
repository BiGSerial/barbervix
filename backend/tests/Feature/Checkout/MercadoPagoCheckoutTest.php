<?php

use App\Actions\Checkout\ManagePaymentAccount;
use App\Domain\Access\SystemRole;
use App\Http\Controllers\Api\V1\MercadoPagoWebhookController;
use App\Models\AuditLog;
use App\Models\CheckoutAttempt;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentProviderAccount;
use App\Models\PaymentTerminal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Mercado Pago (1.33b–e) contra respostas SIMULADAS no formato da documentação oficial
 * (developers.mercadopago.com, consulta em 10/12/2026). Nenhuma chamada real, nenhum pagamento real.
 */
const MP_SECRET = 'segredo-de-teste-das-notificacoes';

beforeEach(function () {
    config([
        'checkout.simulator' => false,
        'checkout.token_key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'checkout.mercadopago.enabled' => true, 'checkout.mercadopago.environment' => 'sandbox',
        'checkout.mercadopago.channels' => ['point' => true, 'qr' => true, 'pix' => true],
        'checkout.mercadopago.client_id' => '1234567890', 'checkout.mercadopago.client_secret' => 'segredo-app',
        'checkout.mercadopago.redirect_uri' => 'https://app.exemplo.test/integracoes/mercadopago/retorno',
        'checkout.mercadopago.webhook_secret' => MP_SECRET,
    ]);
    Http::preventStrayRequests();
});

/**
 * Operadora falsa com estado: ordens por chave de idempotência (repetir a chave devolve a mesma ordem).
 *
 * @return object{orders: array<string, array<string, mixed>>, keys: array<string, string>, tokens: int, fail_create: int, user: string}
 */
function mpFake(): object
{
    $mp = new class
    {
        public array $orders = [];

        public array $keys = [];

        public int $tokens = 0;

        public int $failCreate = 0;

        public string $user = '998877';

        public array $bodies = [];
    };
    Http::fake(function (HttpRequest $r) use ($mp) {
        $url = $r->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (! str_starts_with($url, 'https://api.mercadopago.com/')) {
            return Http::response([], 404);
        }
        if ($path === '/oauth/token') {
            $mp->tokens++;
            $d = $r->data();
            if (($d['grant_type'] ?? '') === 'refresh_token' && ($d['refresh_token'] ?? '') === 'TG-usado') {
                return Http::response(['error' => 'invalid_grant'], 400);
            }

            return Http::response(['access_token' => 'APP_USR-acesso-'.$mp->tokens, 'token_type' => 'bearer', 'expires_in' => 15552000,
                'scope' => 'offline_access read write', 'user_id' => (int) $mp->user, 'refresh_token' => 'TG-'.$mp->tokens, 'live_mode' => false]);
        }
        if ($path === '/v1/orders' && $r->method() === 'POST') {
            $key = $r->header('X-Idempotency-Key')[0] ?? '';
            if ($mp->failCreate > 0) {
                $mp->failCreate--;
                $mp->keys[$key] ??= 'ORD01TESTE'.strtoupper(substr(md5($key), 0, 10)); // a ordem nasce, a resposta se perde

                $mp->orders[$mp->keys[$key]] ??= ['body' => $r->data(), 'status' => 'created'];
                throw new ConnectionException('timeout');
            }
            $id = $mp->keys[$key] ??= 'ORD01TESTE'.strtoupper(substr(md5($key), 0, 10));
            $mp->orders[$id] ??= ['body' => $r->data(), 'status' => $r->data()['type'] === 'online' ? 'action_required' : 'created'];
            $mp->bodies[] = $r->data();

            return Http::response(mpOrder($mp, $id), 201);
        }
        if (preg_match('#^/v1/orders/([A-Za-z0-9]+)$#', $path, $m)) {
            return isset($mp->orders[$m[1]]) ? Http::response(mpOrder($mp, $m[1])) : Http::response(['errors' => [['code' => 'order_not_found']]], 404);
        }
        if (preg_match('#^/v1/orders/([A-Za-z0-9]+)/cancel$#', $path, $m)) {
            $o = &$mp->orders[$m[1]];
            if ($o['status'] === 'at_terminal') {
                return Http::response(mpOrder($mp, $m[1]), 202); // pedido ao terminal: não é confirmação
            }
            if ($o['status'] !== 'created') {
                return Http::response(['errors' => [['code' => 'cannot_cancel_order']]], 409);
            }
            $o['status'] = 'canceled';

            return Http::response(mpOrder($mp, $m[1]));
        }
        if ($path === '/terminals/v1/list') {
            return Http::response(['data' => ['terminals' => [
                ['id' => 'NEWLAND_N950__SBX0000001', 'pos_id' => 1, 'store_id' => '1', 'external_pos_id' => 'X1', 'operating_mode' => 'STANDALONE'],
                ['id' => 'NEWLAND_N950__SBX0000002', 'pos_id' => 2, 'store_id' => '1', 'external_pos_id' => 'X2', 'operating_mode' => 'PDV'],
            ]], 'paging' => ['total' => 2, 'offset' => 0, 'limit' => 50]]);
        }
        if ($path === '/terminals/v1/setup') {
            return Http::response($r->data());
        }
        if (preg_match('#^/users/\d+/stores$#', $path)) {
            return Http::response(['id' => 1234567, 'name' => $r->data()['name'], 'external_id' => $r->data()['external_id']]);
        }
        if ($path === '/v2/pos') {
            return Http::response(['id' => 7654321, 'status' => 'active', 'external_id' => $r->data()['external_id']], 201);
        }

        return Http::response(['message' => 'não simulado'], 404);
    });

    return $mp;
}

/** Ordem no formato da Orders API (Point/QR/online). */
function mpOrder(object $mp, string $id, ?string $user = null): array
{
    $o = $mp->orders[$id];
    $b = $o['body'];
    $amount = $b['transactions']['payments'][0]['amount'];
    $payment = ['id' => 'PAY01'.substr($id, -8), 'amount' => $amount, 'status' => $o['status'], 'status_detail' => $o['status'] === 'processed' ? 'accredited' : $o['status']];
    if ($o['status'] === 'processed') {
        $payment += ['paid_amount' => $o['paid'] ?? $amount, 'payment_method' => ['type' => $o['method'] ?? 'debit_card', 'id' => 'master', 'installments' => 1]];
    }
    if ($b['type'] === 'online') {
        $payment['payment_method'] = ($payment['payment_method'] ?? []) + ['id' => 'pix', 'type' => 'bank_transfer', 'qr_code' => '00020126PIXCOPIAECOLA'.substr($id, -6), 'qr_code_base64' => 'iVBOR', 'ticket_url' => 'https://exemplo.test'];
    }

    return ['id' => $id, 'type' => $b['type'], 'user_id' => $o['user'] ?? $mp->user, 'external_reference' => $b['external_reference'], 'currency' => 'BRL',
        'status' => $o['status'], 'status_detail' => $o['status'], 'processing_mode' => 'automatic',
        'type_response' => $b['type'] === 'qr' ? ['qr_data' => '00020101021226QRDINAMICO'.substr($id, -6)] : null,
        'transactions' => ['payments' => [$payment]]];
}

function mpConnect(array $s): void
{
    $url = test()->postJson(api($s['org'], '/payment-integrations/mercadopago/connect'))->assertOk()->json('data.authorization_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://auth.mercadopago.com/authorization?')->and($q['code_challenge_method'])->toBe('S256')
        ->and($q['redirect_uri'])->toBe('https://app.exemplo.test/integracoes/mercadopago/retorno');
    test()->postJson(api($s['org'], '/payment-integrations/mercadopago/callback'), ['state' => $q['state'], 'code' => 'TG-codigo'])
        ->assertOk()->assertJsonPath('data.account.status', 'active');
}

/** Liga a primeira maquininha à unidade. */
function mpTerminal(array $s, int $index = 0, string $label = 'Balcão'): string
{
    $terms = test()->postJson(api($s['org'], '/payment-integrations/mercadopago/terminals/sync'))->assertOk()->json('data.terminals');
    $id = $terms[$index]['id'];
    test()->putJson(api($s['org'], "/payment-integrations/mercadopago/terminals/{$id}"), ['unit_id' => $s['unit']->id, 'label' => $label])->assertOk();

    return $id;
}

function mpWebhook(string $orderId, ?string $secret = MP_SECRET, string $requestId = 'req-1'): TestResponse
{
    $ts = '1765400000000';
    $sig = hash_hmac('sha256', 'id:'.strtolower($orderId).';request-id:'.$requestId.';ts:'.$ts.';', (string) $secret);

    return test()->withHeaders(['x-signature' => "ts={$ts},v1={$sig}", 'x-request-id' => $requestId])
        ->postJson("/api/v1/webhooks/mercadopago?data.id={$orderId}&type=order", ['action' => 'order.processed', 'type' => 'order', 'data' => ['id' => $orderId, 'status' => 'processed']]);
}

/** Segunda comanda fechada, de outro atendimento (10:00). */
function mpSecondTab(array $s, string $first): array
{
    at('09:50');
    $appointment = book($s['org'], $s, '10:00', [$s['corte'], $s['barba']])->assertCreated()->json('data.id');
    test()->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated();
    at('10:00');
    $visit = callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->json('data.id');
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'start'])->assertOk();
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'finish'])->assertOk();
    $id = collect(test()->getJson(api($s['org'], '/tabs'))->json('data'))->where('status', 'closed')->pluck('id')->reject(fn ($t) => $t === $first)->first();

    return test()->getJson(api($s['org'], "/tabs/{$id}"))->assertJsonPath('data.status', 'closed')->json('data');
}

function mpStart(array $s, array $tab, string $channel, ?string $method = null, array $extra = []): TestResponse
{
    return test()->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout"), ['version' => $tab['version'], 'channel' => $channel, 'method_id' => $method ?? methods($s)['credit'] ?? methods($s)['pix']] + $extra);
}

it('conecta a conta por OAuth (state de uso único + PKCE), cifra tokens e renova com rotação do refresh_token', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    $account = inOrg($s['org'], fn () => PaymentProviderAccount::query()->firstOrFail());
    expect($account->getRawOriginal('access_token'))->not->toContain('APP_USR')->and($account->external_user_id)->toBe('998877');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/oauth/token') && $r['grant_type'] === 'authorization_code'
        && strlen((string) $r['code_verifier']) === 64 && $r['redirect_uri'] === 'https://app.exemplo.test/integracoes/mercadopago/retorno');

    // state usado não serve de novo
    $this->postJson(api($s['org'], '/payment-integrations/mercadopago/callback'), ['state' => 'qualquer', 'code' => 'x'])->assertStatus(403)
        ->assertJsonPath('error.code', 'provider_oauth_state_invalid');

    // perto do vencimento: renova uma vez e guarda o refresh_token novo
    $this->travel(176)->days();
    $tokens = $mp->tokens;
    $this->postJson(api($s['org'], '/payment-integrations/mercadopago/terminals/sync'))->assertOk();
    expect($mp->tokens)->toBe($tokens + 1);
    $renewed = inOrg($s['org'], fn () => PaymentProviderAccount::query()->firstOrFail());
    expect(ManagePaymentAccount::crypt()->decryptString((string) $renewed->refresh_token))->toBe('TG-'.$mp->tokens)
        ->and($renewed->expires_at->isAfter(now()->addDays(170)))->toBeTrue();
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'checkout.account_connected')->first()->new_values))->not->toHaveKey('access_token');

    // refresh recusado: conta expira e o painel pede nova conexão
    inOrg($s['org'], fn () => $renewed->forceFill(['refresh_token' => ManagePaymentAccount::crypt()->encryptString('TG-usado'), 'expires_at' => now()->addDay()])->save());
    $this->postJson(api($s['org'], '/payment-integrations/mercadopago/terminals/sync'))->assertStatus(409)->assertJsonPath('error.code', 'provider_disconnected');
    $this->getJson(api($s['org'], '/payment-integrations/mercadopago'))->assertJsonPath('data.account.status', 'expired')->assertJsonPath('data.allowed_actions', ['connect']);
});

it('Point: reserva a maquininha, cria a ordem sem taxa nem split e só baixa após consulta autenticada', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    $terminal = mpTerminal($s);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/terminals/v1/setup') && $r['terminals'][0]['operating_mode'] === 'PDV');
    $tab = payableTab($s);
    openCash($s);

    $a = mpStart($s, $tab, 'point')->assertCreated()->json('data');
    expect($a)->toMatchArray(['status' => 'pending', 'provider' => 'mercadopago', 'terminal' => 'Balcão', 'simulated' => false]);
    $body = $mp->bodies[0];
    expect($body['type'])->toBe('point')->and($body['transactions']['payments'][0]['amount'])->toBe('80.00')
        ->and($body['external_reference'])->toBe($a['id'])->and($body['config']['point']['terminal_id'])->toBe('NEWLAND_N950__SBX0000001')
        ->and(json_encode($body))->not->toContain('fee')->not->toContain('split')->not->toContain('Carlos');
    expect(inOrg($s['org'], fn () => PaymentTerminal::query()->whereKey($terminal)->value('status')))->toBe('busy');

    // o navegador não paga: consulta com a ordem ainda criada
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertJsonPath('data.status', 'pending');
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertJsonPath('data.status', 'closed');

    // pago no cartão de crédito: baixa uma vez, forma efetiva = crédito (vira a receber do cartão)
    $mp->orders[$a['external_id']]['status'] = 'processed';
    $mp->orders[$a['external_id']]['method'] = 'credit_card';
    mpWebhook($a['external_id'])->assertOk();
    mpWebhook($a['external_id'])->assertOk(); // repetido: ignorado
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertJsonPath('data.status', 'approved');
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertJsonPath('data.status', 'paid');
    expect(inOrg($s['org'], fn () => Payment::query()->where('tab_id', $tab['id'])->count()))->toBe(1)
        ->and(inOrg($s['org'], fn () => PaymentMethod::query()->whereKey(Payment::query()->where('tab_id', $tab['id'])->value('payment_method_id'))->value('kind')))->toBe('credit')
        ->and(inOrg($s['org'], fn () => PaymentTerminal::query()->whereKey($terminal)->value('status')))->toBe('available')
        ->and(DB::table('payment_webhook_events')->where('resource_id', $a['external_id'])->count())->toBe(1);
});

it('webhook: assinatura inválida é recusada; corpo dizendo "pago" não paga; valor ou conta divergente vai para revisão', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    mpTerminal($s);
    $tab = payableTab($s);
    openCash($s);
    $a = mpStart($s, $tab, 'point')->json('data');

    mpWebhook($a['external_id'], 'segredo-errado')->assertStatus(401);
    mpWebhook($a['external_id'], null, 'req-2')->assertStatus(401);
    mpWebhook($a['external_id'], MP_SECRET, 'req-3')->assertOk(); // assinatura certa, mas a ordem continua "created" na consulta
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertJsonPath('data.status', 'closed');
    expect(MercadoPagoWebhookController::verify('ts=1,v1='.str_repeat('0', 64), 'ORD1', 'r', MP_SECRET))->toBeFalse();

    // pago com valor diferente: não baixa, exceção para revisão
    $mp->orders[$a['external_id']]['status'] = 'processed';
    $mp->orders[$a['external_id']]['paid'] = '8.00';
    mpWebhook($a['external_id'], MP_SECRET, 'req-4')->assertOk();
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}/checkout"))->assertJsonPath('data.attempt.status', 'exception');
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertJsonPath('data.status', 'closed');

    // ordem de outra conta: exceção
    $b = mpStart($s, $tab, 'point')->assertCreated()->json('data');
    $mp->orders[$b['external_id']]['status'] = 'processed';
    $mp->orders[$b['external_id']]['user'] = '111';
    $this->postJson(api($s['org'], "/checkout-attempts/{$b['id']}/refresh"))->assertJsonPath('data.status', 'exception');
    expect(inOrg($s['org'], fn () => Payment::query()->where('tab_id', $tab['id'])->count()))->toBe(0);
});

it('fila da maquininha: segunda comanda espera, recebe o terminal quando o primeiro termina; nunca duas no mesmo', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    mpTerminal($s);
    $tab1 = payableTab($s);
    $tab2 = mpSecondTab($s, $tab1['id']);
    openCash($s);
    $a = mpStart($s, $tab1, 'point')->json('data');
    $b = mpStart($s, $tab2, 'point')->assertCreated()->json('data');
    expect($b)->toMatchArray(['status' => 'queued', 'terminal' => null])->and(count($mp->bodies))->toBe(1);

    // o primeiro é cancelado na operadora → a fila anda e a segunda vai para a maquininha
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/cancel"))->assertJsonPath('data.status', 'cancelled');
    $this->postJson(api($s['org'], "/checkout-attempts/{$b['id']}/refresh"))->assertJsonPath('data.status', 'pending')->assertJsonPath('data.terminal', 'Balcão');
    expect(count($mp->bodies))->toBe(2)->and(inOrg($s['org'], fn () => PaymentTerminal::query()->whereNotNull('current_attempt_id')->count()))->toBe(1);

    // cobrança no terminal: cancelamento responde 202 e não é confirmação
    $mp->orders[$mp->keys[array_key_last($mp->keys)]]['status'] = 'at_terminal';
    $this->postJson(api($s['org'], "/checkout-attempts/{$b['id']}/cancel"))->assertJsonPath('data.status', 'pending');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/cancel') && $r->hasHeader('x-allow-cancelable-status', 'at_terminal'));
});

it('sem resposta ao criar: fica "unknown" e a conciliação repete com a MESMA chave, sem duplicar a ordem', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    $tab = payableTab($s);
    openCash($s);
    $mp->failCreate = 1;
    $a = mpStart($s, $tab, 'pix', methods($s)['pix'], ['payer_email' => 'pagador@exemplo.test'])->assertCreated()->json('data');
    expect($a['status'])->toBe('unknown')->and($a['external_id'])->toBeNull();
    pay($s, $tab, [['method_id' => methods($s)['cash'], 'amount_cents' => 8000]])->assertStatus(409)->assertJsonPath('error.code', 'checkout_in_progress');

    $this->travel(1)->minutes();
    $this->artisan('barbervix:checkout-reconcile')->assertSuccessful();
    $after = $this->getJson(api($s['org'], "/tabs/{$tab['id']}/checkout"))->json('data.attempt');
    expect($after['status'])->toBe('pending')->and($after['qr_data'])->toStartWith('00020126PIXCOPIAECOLA')->and(count($mp->orders))->toBe(1);
    $sent = collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/v1/orders'))->map(fn ($p) => $p[0]->header('X-Idempotency-Key')[0]);
    // a primeira chamada (sem resposta) não fica registrada no fake; a ordem é uma só e a chave, a mesma
    expect($sent->unique()->count())->toBe(1)->and(count($mp->keys))->toBe(1);
    expect($mp->bodies[0]['payer']['email'])->toBe('pagador@exemplo.test')->and($mp->bodies[0]['transactions']['payments'][0]['payment_method'])->toBe(['id' => 'pix', 'type' => 'bank_transfer'] + $mp->bodies[0]['transactions']['payments'][0]['payment_method']);
    expect(inOrg($s['org'], fn () => DB::table('checkout_attempts')->value('qr_data')))->not->toContain('PIXCOPIAECOLA'); // cifrado
    expect(json_encode(inOrg($s['org'], fn () => AuditLog::query()->get()->toArray())))->not->toContain('pagador@exemplo.test');

    // pago e confirmado pela conciliação
    $mp->orders[$after['external_id']]['status'] = 'processed';
    $mp->orders[$after['external_id']]['method'] = 'bank_transfer';
    $this->travel(1)->minutes();
    $this->artisan('barbervix:checkout-reconcile')->assertSuccessful();
    $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->assertJsonPath('data.status', 'paid');
});

it('QR dinâmico: cria loja e caixa da unidade e devolve o QR; pendente vencido é cancelado na operadora', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    $this->postJson(api($s['org'], "/payment-integrations/mercadopago/units/{$s['unit']->id}"), ['street_name' => 'Rua A', 'street_number' => '10', 'city_name' => 'Vitória', 'state_name' => 'Espírito Santo'])
        ->assertOk()->assertJsonPath('data.units.0.pos', fn ($v) => str_ends_with((string) $v, 'C1'));
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/pos') && $r->hasHeader('X-Idempotency-Key'));
    $tab = payableTab($s);
    openCash($s);
    $a = mpStart($s, $tab, 'qr', methods($s)['pix'])->assertCreated()->json('data');
    expect($a['qr_data'])->toStartWith('00020101021226QRDINAMICO')->and($mp->bodies[0]['config']['qr']['mode'])->toBe('dynamic')
        ->and($mp->bodies[0]['items'][0]['unit_price'])->toBe('80.00')->and($mp->bodies[0])->not->toHaveKey('marketplace_fee');

    $this->travel(11)->minutes();
    $this->postJson(api($s['org'], "/checkout-attempts/{$a['id']}/refresh"))->assertJsonPath('data.status', 'expired')->assertJsonPath('data.qr_data', null);
    expect($mp->orders[$a['external_id']]['status'])->toBe('canceled');
});

it('autoatendimento: link do cliente sem dados pessoais; maquininha reservada só recebe a ordem quando o cliente confirma presença', function () {
    $s = agendaScenario();
    $mp = mpFake();
    mpConnect($s);
    mpTerminal($s);
    $tab = payableTab($s);
    openCash($s);
    $link = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout/link"), ['version' => $tab['version']])->assertCreated()->json('data');
    expect(inOrg($s['org'], fn () => DB::table('checkout_links')->value('token_hash')))->toBe(hash('sha256', $link['token']));

    $guest = fn () => $this->app['auth']->forgetGuards();
    $guest();
    $page = $this->getJson("/api/v1/public/checkout/{$link['token']}")->assertOk()->json('data');
    expect($page)->toMatchArray(['tab_number' => $tab['number'], 'total_label' => 'R$ 80,00', 'paid' => false])
        ->and(json_encode($page))->not->toContain('Carlos')->not->toContain('99999');
    $this->getJson('/api/v1/public/checkout/'.str_repeat('a', 43))->assertNotFound();

    $started = $this->postJson("/api/v1/public/checkout/{$link['token']}", ['channel' => 'point'])->assertCreated()->json('data.attempt');
    expect($started)->toMatchArray(['status' => 'queued', 'terminal' => 'Balcão', 'allowed_actions' => ['ready', 'cancel']])->and($mp->bodies)->toBe([]);
    $this->postJson("/api/v1/public/checkout/{$link['token']}/ready")->assertOk()->assertJsonPath('data.attempt.status', 'pending');
    expect(count($mp->bodies))->toBe(1);

    $id = array_key_first($mp->orders);
    $mp->orders[$id]['status'] = 'processed';
    mpWebhook($id)->assertOk();
    $this->getJson("/api/v1/public/checkout/{$link['token']}")->assertOk()->assertJsonPath('data.paid', true)->assertJsonPath('data.channels', []);
    $this->postJson("/api/v1/public/checkout/{$link['token']}", ['channel' => 'pix'])->assertNotFound();
    expect(inOrg($s['org'], fn () => Payment::query()->where('tab_id', $tab['id'])->count()))->toBe(1);
});

it('cliente que não chega à maquininha perde a reserva; o terminal volta a ficar livre', function () {
    $s = agendaScenario();
    mpFake();
    mpConnect($s);
    $terminal = mpTerminal($s);
    $tab = payableTab($s);
    openCash($s);
    $link = $this->postJson(api($s['org'], "/tabs/{$tab['id']}/checkout/link"), ['version' => $tab['version']])->json('data');
    $this->postJson("/api/v1/public/checkout/{$link['token']}", ['channel' => 'point'])->assertCreated();
    $this->travel(3)->minutes();
    $this->artisan('barbervix:checkout-reconcile')->assertSuccessful();
    expect(inOrg($s['org'], fn () => CheckoutAttempt::query()->value('status')))->toBe('expired')
        ->and(inOrg($s['org'], fn () => PaymentTerminal::query()->whereKey($terminal)->value('status')))->toBe('available');
});

it('permissões, chaves desligadas e desconexão protegida', function () {
    $s = agendaScenario();
    mpFake();
    $this->getJson(api($s['org'], '/payment-integrations/mercadopago'))->assertOk()->assertJsonPath('data.allowed_actions', ['connect']);
    $tab = payableTab($s);
    expect($this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data.allowed_actions'))->not->toContain('external_checkout');

    // produção exige a segunda chave
    config(['checkout.mercadopago.environment' => 'production']);
    $this->postJson(api($s['org'], '/payment-integrations/mercadopago/connect'))->assertStatus(503)->assertJsonPath('error.code', 'checkout_unavailable');
    config(['checkout.mercadopago.environment' => 'sandbox']);

    mpConnect($s);
    mpTerminal($s);
    openCash($s);
    $this->travel(1)->minutes(); // limite de ações sensíveis por minuto
    mpStart($s, $tab, 'point')->assertCreated();
    $this->postJson(api($s['org'], '/payment-integrations/mercadopago/disconnect'), ['reason' => 'troca de conta'])->assertStatus(409)->assertJsonPath('error.code', 'checkout_in_progress');

    // recepção opera o caixa, mas não mexe na integração
    $reception = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($reception);
    $this->getJson(api($s['org'], '/payment-integrations/mercadopago'))->assertNotFound();
    $this->postJson(api($s['org'], '/payment-integrations/mercadopago/connect'))->assertNotFound();

    // webhook com a integração desligada não faz nada
    config(['checkout.mercadopago.enabled' => false]);
    mpWebhook('ORD01QUALQUER')->assertOk();
    expect(DB::table('payment_webhook_events')->count())->toBe(0);
});
