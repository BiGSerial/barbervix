<?php

use App\Domain\Access\SystemRole;
use App\Domain\Billing\BillingStatus;
use App\Domain\Usage\UsageMeter;
use App\Mail\MailBrand;
use App\Mail\TestMail;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/** 1.38: Painel BarberVix gerencia clientes: planos, cobrança, situação de pagamento e consumo. */
function billingAdmin(): User
{
    $admin = User::create(['name' => 'Equipe BarberVix', 'email' => 'equipe@barbervix.test', 'password' => 'segredo123', 'status' => User::STATUS_ACTIVE]);
    Artisan::call('barbervix:platform-admin', ['email' => 'equipe@barbervix.test']);

    return $admin;
}

/** @return array<string, mixed> */
function planData(array $over = []): array
{
    return ['name' => 'Pro', 'monthly_price_cents' => 14990, 'max_units' => 2, 'max_professionals' => 2,
        'max_storage_mb' => 500, 'max_emails_month' => 1000, 'includes_customization' => false, ...$over];
}

function subscribe(Organization $org, string $planId, array $over = []): void
{
    test()->putJson("/api/v1/platform/organizations/{$org->id}/subscription",
        ['plan_id' => $planId, 'billing_day' => 10, 'starts_on' => '2026-11', ...$over])->assertOk();
}

afterEach(fn () => CarbonImmutable::setTestNow());

it('só administradores da plataforma veem planos e cobranças', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->getJson('/api/v1/platform/plans')->assertNotFound();
    $this->getJson("/api/v1/platform/organizations/{$org->id}/account")->assertNotFound();
});

it('plano com limites; assinatura copia unidades e personalização para a barbearia (A3) e é auditada', function () {
    ['org' => $org] = makeOrganization();
    $this->actingAs(billingAdmin());
    $plan = $this->postJson('/api/v1/platform/plans', planData())->assertCreated()->json('data');
    $this->postJson('/api/v1/platform/plans', planData())->assertStatus(422); // nome único

    subscribe($org, $plan['id'], ['price_cents' => 9990]);
    $org->refresh();
    expect($org->unit_limit)->toBe(2)->and($org->features['customization'])->toBeFalse();

    $account = $this->getJson("/api/v1/platform/organizations/{$org->id}/account")->assertOk()->json('data');
    expect($account['subscription']['monthly_cents'])->toBe(9990)->and($account['billing']['state'])->toBe('current');

    // Limite do plano muda => barbearias do plano recebem o novo limite.
    $this->patchJson("/api/v1/platform/plans/{$plan['id']}", planData(['max_units' => 5, 'includes_customization' => true]))->assertOk();
    $org->refresh();
    expect($org->unit_limit)->toBe(5)->and($org->features['customization'])->toBeTrue();

    // PL4: plano desativado não vale para nova assinatura.
    $other = $this->postJson('/api/v1/platform/plans', planData(['name' => 'Antigo', 'active' => false]))->json('data');
    ['org' => $org2] = makeOrganization('Outra', 'outra@exemplo.com');
    $this->putJson("/api/v1/platform/organizations/{$org2->id}/subscription", ['plan_id' => $other['id'], 'billing_day' => 5, 'starts_on' => '2026-12'])
        ->assertStatus(422)->assertJsonPath('error.code', 'plan_inactive');
    expect(DB::table('platform_audit_logs')->where('action', 'platform.subscription_saved')->count())->toBe(1);
});

it('demonstração não tem plano nem cobrança (A2)', function () {
    ['org' => $org] = makeOrganization();
    $org->forceFill(['demo' => true])->save();
    $this->actingAs(billingAdmin());
    $plan = $this->postJson('/api/v1/platform/plans', planData())->json('data');
    $this->putJson("/api/v1/platform/organizations/{$org->id}/subscription", ['plan_id' => $plan['id'], 'billing_day' => 10, 'starts_on' => '2026-12'])
        ->assertStatus(409)->assertJsonPath('error.code', 'demo_not_billable');
});

it('gera a cobrança do mês sem duplicar, com o valor do momento (F1, F2, PL3)', function () {
    CarbonImmutable::setTestNow('2026-12-03 12:00:00');
    ['org' => $org] = makeOrganization();
    $this->actingAs(billingAdmin());
    $plan = $this->postJson('/api/v1/platform/plans', planData())->json('data');
    subscribe($org, $plan['id'], ['starts_on' => '2027-01']);

    Artisan::call('barbervix:billing-generate');
    expect(Invoice::query()->count())->toBe(0); // antes do início

    subscribe($org, $plan['id'], ['starts_on' => '2026-12']);
    Artisan::call('barbervix:billing-generate');
    Artisan::call('barbervix:billing-generate');
    $invoice = Invoice::query()->sole();
    expect($invoice->amount_cents)->toBe(14990)->and($invoice->due_on->toDateString())->toBe('2026-12-10')->and($invoice->status)->toBe('open');

    $this->patchJson("/api/v1/platform/plans/{$plan['id']}", planData(['monthly_price_cents' => 19990]))->assertOk();
    expect($invoice->refresh()->amount_cents)->toBe(14990);
    $this->postJson("/api/v1/platform/organizations/{$org->id}/invoices")->assertOk();
    expect(Invoice::query()->count())->toBe(1);
});

it('situação: vencida, aviso ao dono e só leitura; pagamento devolve tudo ao normal (S, F4)', function () {
    CarbonImmutable::setTestNow('2026-12-01 12:00:00');
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $reception = makeMember($org, SystemRole::Cashier);
    $admin = billingAdmin();
    $this->actingAs($admin);
    $plan = $this->postJson('/api/v1/platform/plans', planData())->json('data');
    subscribe($org, $plan['id'], ['billing_day' => 1, 'starts_on' => '2026-12']);
    $this->postJson("/api/v1/platform/organizations/{$org->id}/invoices")->assertOk();
    $invoice = Invoice::query()->sole();

    CarbonImmutable::setTestNow('2026-12-03 12:00:00');
    expect(BillingStatus::of($org)->state)->toBe('overdue');
    $this->actingAs($owner)->getJson('/api/v1/me')->assertJsonPath('data.organizations.0.billing_notice', null);

    CarbonImmutable::setTestNow('2026-12-07 12:00:00');
    expect(BillingStatus::of($org)->state)->toBe('warning');
    $notice = $this->actingAs($owner)->getJson('/api/v1/me')->json('data.organizations.0.billing_notice');
    expect($notice['state'])->toBe('warning')->and($notice['message'])->toContain('01/12/2026')->toContain('15/12/2026')->not->toContain('149');
    $this->actingAs($reception)->getJson('/api/v1/me')->assertJsonPath('data.organizations.0.billing_notice', null);
    $this->actingAs($owner)->postJson(api($org, '/units'), ['name' => 'Nova', 'timezone' => 'America/Sao_Paulo'])->assertCreated();

    CarbonImmutable::setTestNow('2026-12-16 12:00:00');
    expect(BillingStatus::of($org)->state)->toBe('read_only');
    $this->actingAs($reception)->getJson('/api/v1/me')->assertJsonPath('data.organizations.0.billing_notice.read_only', true);
    $this->actingAs($owner)->postJson(api($org, '/units'), ['name' => 'Outra', 'timezone' => 'America/Sao_Paulo'])
        ->assertStatus(423)->assertJsonPath('error.code', 'billing_read_only');
    $this->getJson(api($org, '/units'))->assertOk(); // consulta continua

    // S4: prazo extra segura em "vencida".
    $this->actingAs($admin);
    subscribe($org, $plan['id'], ['billing_day' => 1, 'starts_on' => '2026-12', 'grace_until' => '2026-12-20']);
    expect(BillingStatus::of($org)->state)->toBe('overdue');
    subscribe($org, $plan['id'], ['billing_day' => 1, 'starts_on' => '2026-12', 'grace_until' => null]);

    // F4: data futura recusada; pagamento devolve ao normal (S5).
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/pay", ['paid_on' => '2026-12-17', 'method' => 'pix'])->assertStatus(422);
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/pay", ['paid_on' => '2026-12-16', 'method' => 'pix', 'reference' => 'E123'])->assertOk()
        ->assertJsonPath('data.billing.state', 'current')->assertJsonPath('data.invoices.0.status_label', 'Paga');
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/pay", ['paid_on' => '2026-12-16', 'method' => 'pix'])->assertStatus(409)->assertJsonPath('error.code', 'invoice_not_open');
    $this->actingAs($owner)->postJson(api($org, '/units'), ['name' => 'Outra', 'timezone' => 'America/Sao_Paulo'])->assertCreated();

    // F5, F6: desfazer exige motivo; paga não cancela direto.
    $this->actingAs($admin);
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/void", ['reason' => 'teste'])->assertStatus(409);
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/reopen", [])->assertStatus(422);
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/reopen", ['reason' => 'Pix devolvido'])->assertOk()->assertJsonPath('data.billing.state', 'read_only');
    $this->postJson("/api/v1/platform/invoices/{$invoice->id}/void", ['reason' => 'Cortesia de dezembro'])->assertOk()->assertJsonPath('data.billing.state', 'current');
    expect(DB::table('platform_audit_logs')->whereIn('action', ['platform.invoice_paid', 'platform.invoice_reopened', 'platform.invoice_voided'])->count())->toBe(3);

    // Resumo do painel.
    $summary = $this->getJson('/api/v1/platform/organizations')->json('meta.summary');
    expect($summary['with_plan'])->toBe(1)->and($summary['monthly_recurring_cents'])->toBe(14990)->and($summary['month_billed_cents'])->toBe(0);
});

it('limite de profissionais do plano bloqueia o próximo cadastro (L2)', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $this->actingAs(billingAdmin());
    $plan = $this->postJson('/api/v1/platform/plans', planData(['max_professionals' => 1]))->json('data');
    subscribe($org, $plan['id']);

    $this->actingAs($owner)->postJson(api($org, '/professionals'), ['display_name' => 'João', 'unit_ids' => [$unit->id]])->assertCreated();
    $this->postJson(api($org, '/professionals'), ['display_name' => 'Pedro', 'unit_ids' => [$unit->id]])
        ->assertStatus(422)->assertJsonPath('error.code', 'professional_limit_reached');
});

it('consumo: contagens por dia, sem dado pessoal, copiadas sem somar em dobro (U)', function () {
    CarbonImmutable::setTestNow('2026-12-10 12:00:00');
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $org->forceFill(['subdomain' => 'navalha', 'site_enabled' => true])->save();
    $this->actingAs($owner)->getJson(api($org, '/units'))->assertOk();
    $this->getJson(api($org, '/units'))->assertOk();
    $this->getJson('/api/v1/public/sites/navalha')->assertOk();
    Mail::to(['a@exemplo.com', 'b@exemplo.com'])->send((new TestMail(MailBrand::forOrganization($org)))->onConnection('sync'));

    Artisan::call('barbervix:usage-collect', ['--snapshot' => true]);
    Artisan::call('barbervix:usage-collect');
    $row = DB::table('organization_usage_daily')->where('organization_id', $org->id)->where('day', '2026-12-10')->first();
    expect($row->api_requests)->toBe(2)->and($row->active_users)->toBe(1)->and($row->site_views)->toBe(1)
        ->and($row->emails_sent)->toBe(2)->and($row->units)->toBe(0)->and($row->storage_bytes)->toBe(0);
    expect(array_keys((array) $row))->not->toContain('user_id');

    $usage = $this->actingAs(billingAdmin())->getJson("/api/v1/platform/organizations/{$org->id}/account")->json('data.usage');
    expect($usage['days'])->toHaveCount(30)->and($usage['month']['api_requests'])->toBe(2)->and($usage['limits']['emails']['used'])->toBe(2);
    UsageMeter::hit($org->id, 'api_requests', 5);
    expect($this->getJson("/api/v1/platform/organizations/{$org->id}/account")->json('data.usage.month.api_requests'))->toBe(7);
});

it('senha do dono da demonstração: só para conta exclusiva de demo; revoga tokens; sem senha na auditoria (D10)', function () {
    ['org' => $demo, 'owner' => $owner] = makeOrganization('Demo', 'dono@demo.barbervix.local');
    $demo->forceFill(['demo' => true])->save();
    $owner->createToken('celular');
    $admin = billingAdmin();
    $this->actingAs($admin);

    $access = $this->getJson("/api/v1/platform/organizations/{$demo->id}/account")->json('data.demo_access');
    expect($access['owner']['email'])->toBe('dono@demo.barbervix.local')->and($access['owner']['password_settable'])->toBeTrue();
    $this->postJson("/api/v1/platform/organizations/{$demo->id}/demo-owner-password", ['password' => 'curta'])->assertStatus(422);
    $this->postJson("/api/v1/platform/organizations/{$demo->id}/demo-owner-password", ['password' => 'nova-senha-demo'])->assertOk();
    expect(Hash::check('nova-senha-demo', $owner->refresh()->password))->toBeTrue()->and($owner->tokens()->count())->toBe(0);
    expect(DB::table('platform_audit_logs')->where('action', 'platform.demo_owner_password_set')->value('data'))->toBeNull();

    // Dono que também está numa barbearia real: o painel não troca a senha.
    ['org' => $real] = makeOrganization('Real', 'real@exemplo.com');
    inOrg($real, fn () => \App\Models\Membership::create(['user_id' => $owner->id, 'role_id' => roleId($real, SystemRole::Manager), 'all_units' => true, 'status' => 'active']));
    $this->postJson("/api/v1/platform/organizations/{$demo->id}/demo-owner-password", ['password' => 'outra-senha-1'])
        ->assertStatus(409)->assertJsonPath('error.code', 'demo_owner_shared');
    $this->postJson("/api/v1/platform/organizations/{$real->id}/demo-owner-password", ['password' => 'outra-senha-1'])->assertStatus(409);
});
