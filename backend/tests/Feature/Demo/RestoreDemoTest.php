<?php

use App\Actions\Demo\RestoreDemo;
use App\Domain\Access\SystemRole;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Tab;
use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** S4: barbearia de demonstração restaurável, com cenário relativo a agora. */
function demoOrg(): array
{
    test()->travelTo(CarbonImmutable::parse('2027-03-10 15:00:00', 'America/Sao_Paulo'));
    $s = makeOrganization('Demonstração');
    $s['org']->forceFill(['demo' => true])->save();

    return $s;
}

/** @return array<string, int> */
function demoCounts(Organization $org): array
{
    return inOrg($org, fn () => [
        'units' => Unit::query()->count(),
        'clients' => Client::query()->count(),
        'paid' => Tab::query()->where('status', Tab::PAID)->count(),
        'open_tabs' => Tab::query()->where('status', Tab::OPEN)->count(),
        'closed_cash' => CashSession::query()->where('status', CashSession::CLOSED)->count(),
        'open_cash' => CashSession::query()->where('status', '!=', CashSession::CLOSED)->count(),
        'waiting' => Visit::query()->where('status', Visit::WAITING)->count(),
        'in_service' => Visit::query()->where('status', Visit::IN_SERVICE)->count(),
        'tomorrow' => Appointment::query()->where('status', Appointment::SCHEDULED)->where('starts_at', '>=', CarbonImmutable::parse('2027-03-11', 'America/Sao_Paulo'))->count(),
    ]);
}

it('restaura com o cenário de hoje: histórico pago, caixa aberto, fila viva e agenda de amanhã (D3, D5)', function () {
    ['org' => $org, 'owner' => $owner] = demoOrg();
    ['org' => $other] = makeOrganization('Barbearia Real');
    $otherUnit = makeUnit($other, 'Matriz');

    $started = microtime(true);
    app(RestoreDemo::class)($org, $owner);
    $seconds = microtime(true) - $started;

    $c = demoCounts($org);
    expect($c['units'])->toBe(1)->and($c['clients'])->toBe(12)
        ->and($c['paid'])->toBeGreaterThan(40)
        ->and($c['closed_cash'])->toBe(13)->and($c['open_cash'])->toBe(1)
        ->and($c['waiting'])->toBe(2)->and($c['in_service'])->toBe(1)->and($c['open_tabs'])->toBe(1)
        ->and($c['tomorrow'])->toBeGreaterThanOrEqual(4);
    expect(now()->equalTo(CarbonImmutable::parse('2027-03-10 15:00:00', 'America/Sao_Paulo')))->toBeTrue(); // relógio devolvido
    expect($seconds)->toBeLessThan(60);

    // os números batem: cada comanda paga gerou comissão e pagamento
    $paidTotal = inOrg($org, fn () => (int) DB::table('payments')->where('organization_id', $org->id)->sum('amount_cents'));
    expect($paidTotal)->toBeGreaterThan(0);
    expect(inOrg($org, fn () => DB::table('commission_entries')->where('organization_id', $org->id)->count()))->toBeGreaterThan(40);

    // o dono entra e vê; a equipe de demonstração também
    $this->actingAs($owner)->getJson(api($org, '/units'))->assertOk();
    $me = $this->getJson('/api/v1/me')->json('data.organizations.0');
    expect($me['demo']['can_restore'])->toBeTrue();
    $this->postJson('/api/v1/auth/logout');

    // ERP fictício: empresa, NFS-e em homologação e fevereiro encerrado (versão imutável)
    $erp = fn () => inOrg($org, fn () => [DB::table('fiscal_entities')->count(), DB::table('nfse_profiles')->where('environment', 'homologation')->count(),
        DB::table('period_closings')->where('status', 'closed')->count(), DB::table('period_closing_versions')->count()]);
    expect($erp())->toBe([1, 1, 1, 1]);

    // restaurar de novo não deixa sobras (inclusive a versão encerrada, no descarte declarado)
    app(RestoreDemo::class)($org->refresh(), $owner);
    expect($erp())->toBe([1, 1, 1, 1]);
    expect(demoCounts($org))->toBe($c);
    expect(inOrg($org, fn () => AuditLog::query()->where('action', 'demo.restored')->count()))->toBe(1);

    // a barbearia real não foi tocada
    expect(inOrg($other, fn () => Unit::query()->pluck('id')->all()))->toBe([$otherUnit->id]);
});

it('só o proprietário, com a senha, restaura; barbearia real nunca (D1, D2)', function () {
    ['org' => $org, 'owner' => $owner] = demoOrg();
    $cashier = makeMember($org, SystemRole::Cashier);

    $this->actingAs($cashier)->postJson(api($org, '/demo/restore'), ['password' => 'Senha12345'])->assertStatus(403);
    $this->actingAs($owner)->postJson(api($org, '/demo/restore'), ['password' => 'errada'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_password');
    $this->postJson(api($org, '/demo/restore'), ['password' => 'Senha12345'])->assertOk();
    expect(demoCounts($org)['units'])->toBe(1);

    ['org' => $real, 'owner' => $realOwner] = makeOrganization('Real');
    $this->actingAs($realOwner)->postJson(api($real, '/demo/restore'), ['password' => 'Senha12345'])->assertNotFound()->assertJsonPath('error.code', 'not_demo');
    expect($this->getJson('/api/v1/me')->json('data.organizations.0.demo'))->toBeNull();
    // a marca não se liga depois: o painel não aceita "demo" na edição
    Artisan::call('barbervix:platform-admin', ['email' => $owner->email]);
    $this->actingAs($owner)->patchJson("/api/v1/platform/organizations/{$real->id}", ['demo' => true])->assertOk();
    expect($real->refresh()->demo)->toBeFalse();
    $this->postJson("/api/v1/platform/organizations/{$real->id}/restore-demo")->assertNotFound();
});

it('pelo painel: cadastra demonstração já com o cenário e restaura (D1, D2, D8)', function () {
    test()->travelTo(CarbonImmutable::parse('2027-03-10 22:30:00', 'America/Sao_Paulo')); // fora do horário (D6)
    ['owner' => $admin] = makeOrganization('Vixforge', 'adm@vixforge.test');
    Artisan::call('barbervix:platform-admin', ['email' => 'adm@vixforge.test']);
    $created = $this->actingAs($admin)->postJson('/api/v1/platform/organizations', [
        'name' => 'Demo Clientes', 'owner_name' => 'Demo', 'owner_email' => 'demo-dono@exemplo.com', 'subdomain' => 'demo-clientes', 'demo' => true,
    ])->assertCreated()->json('data');
    expect($created['demo'])->toBeTrue()->and($created['allowed_actions'])->toContain('restore_demo');
    $org = Organization::query()->findOrFail($created['id']);
    $c = demoCounts($org);
    expect($c['waiting'])->toBe(0)->and($c['in_service'])->toBe(0)->and($c['open_cash'])->toBe(1)->and($c['paid'])->toBeGreaterThan(40);

    $this->postJson("/api/v1/platform/organizations/{$org->id}/restore-demo")->assertOk()->assertJsonPath('data.demo', true);
    expect(DB::table('platform_audit_logs')->where('action', 'platform.demo_restored')->count())->toBe(2);
});

it('auditoria segue somente inserção: só a barbearia declarada na transação tem as linhas apagadas', function () {
    ['org' => $a] = makeOrganization('A');
    ['org' => $b] = makeOrganization('B');
    $del = fn (string $org) => DB::transaction(fn () => DB::table('audit_logs')->where('organization_id', $org)->delete());

    expect(fn () => $del($a->id))->toThrow(QueryException::class, 'somente inserção');
    expect(fn () => DB::transaction(function () use ($a, $b) {
        DB::select("SELECT set_config('barbervix.audit_purge_org', ?, true)", [$a->id]);
        DB::table('audit_logs')->where('organization_id', $b->id)->delete(); // outra barbearia: recusado
    }))->toThrow(QueryException::class, 'somente inserção');
    expect(fn () => DB::transaction(function () use ($a) {
        DB::select("SELECT set_config('barbervix.audit_purge_org', ?, true)", [$a->id]);
        DB::table('audit_logs')->where('organization_id', $a->id)->update(['action' => 'x']); // alterar nunca
    }))->toThrow(QueryException::class, 'somente inserção');
    // (a declaração é local da transação: em produção some no fim dela; aqui o teste inteiro é uma transação)
    expect(DB::table('audit_logs')->where('organization_id', $b->id)->count())->toBeGreaterThan(0);
});
