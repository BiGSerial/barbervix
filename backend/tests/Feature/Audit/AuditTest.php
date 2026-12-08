<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    ['org' => $this->org, 'owner' => $this->owner] = makeOrganization();
});

function auditsOf($org): Collection
{
    return inOrg($org, fn () => AuditLog::query()->orderBy('created_at')->get());
}

it('audita criação e alteração de unidade com valores anteriores e novos', function () {
    $id = $this->actingAs($this->owner)->postJson(api($this->org, '/units'), ['name' => 'Centro', 'timezone' => 'America/Sao_Paulo'])
        ->json('data.id');
    $this->actingAs($this->owner)->patchJson(api($this->org, "/units/{$id}"), ['name' => 'Centro Histórico'])->assertOk();

    $log = auditsOf($this->org)->firstWhere('action', 'unit.updated');

    expect($log->actor_user_id)->toBe($this->owner->id)
        ->and($log->auditable_id)->toBe($id)
        ->and($log->unit_id)->toBe($id)
        ->and($log->old_values)->toBe(['name' => 'Centro'])
        ->and($log->new_values)->toBe(['name' => 'Centro Histórico'])
        ->and($log->request_id)->not->toBeNull();
});

it('não grava e-mail nem senha na auditoria', function () {
    Mail::fake();
    $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), [
        'name' => 'Ana', 'email' => 'ana@exemplo.com',
        'role_id' => roleId($this->org, SystemRole::Viewer), 'all_units' => true,
    ])->assertCreated();

    $raw = DB::table('audit_logs')->get()->toJson();

    expect($raw)->not->toContain('ana@exemplo.com')->not->toContain('password');
});

it('audita desativação de membro', function () {
    $pro = makeMember($this->org, SystemRole::Professional);
    $membership = membershipOf($pro, $this->org);

    $this->actingAs($this->owner)->patchJson(api($this->org, "/members/{$membership->id}"), ['status' => 'disabled'])->assertOk();

    $log = auditsOf($this->org)->firstWhere('action', 'member.disabled');
    expect($log->old_values)->toBe(['status' => 'active'])->and($log->new_values)->toBe(['status' => 'disabled']);
});

it('o banco recusa alterar ou apagar auditoria', function (string $sql) {
    $this->actingAs($this->owner)->postJson(api($this->org, '/units'), ['name' => 'Centro', 'timezone' => 'America/Sao_Paulo']);

    expect(fn () => DB::statement($sql))->toThrow(QueryException::class, 'somente inserção');
})->with([
    'update' => "UPDATE audit_logs SET action = 'x'",
    'delete' => 'DELETE FROM audit_logs',
]);

it('lista auditoria só da própria organização e só para quem tem permissão', function () {
    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');
    $this->actingAs($otherOwner)->postJson(api($other, '/units'), ['name' => 'Secreta', 'timezone' => 'America/Sao_Paulo']);
    $this->actingAs($this->owner)->postJson(api($this->org, '/units'), ['name' => 'Centro', 'timezone' => 'America/Sao_Paulo']);

    $actions = collect($this->actingAs($this->owner)->getJson(api($this->org, '/audit-logs?action=unit.'))
        ->assertOk()->json('data'));

    expect($actions)->toHaveCount(1)
        ->and($actions[0]['new_values']['name'])->toBe('Centro')
        ->and($actions[0])->not->toHaveKey('ip_address');

    $cashier = makeMember($this->org, SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($this->org, '/audit-logs'))->assertForbidden();
});

it('registra login e falha de login sem dados pessoais', function () {
    $this->withHeaders(SPA)->postJson('/api/v1/auth/login', ['email' => $this->owner->email, 'password' => 'errada']);
    $this->withHeaders(SPA)->postJson('/api/v1/auth/login', ['email' => $this->owner->email, 'password' => 'Senha12345']);

    $actions = DB::table('audit_logs')->where('auditable_id', $this->owner->id)->pluck('action')->all();

    expect($actions)->toContain('auth.login_failed', 'auth.login');
});

it('histórico traz título e mudanças legíveis e filtra por categoria', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();

    $this->actingAs($owner)->withHeaders(SPA)
        ->postJson(api($org, '/units'), ['name' => 'Praia', 'timezone' => 'America/Sao_Paulo'])->assertCreated();

    $res = $this->getJson(api($org, '/audit-logs?category=units'))->assertOk();
    expect($res->json('data'))->toHaveCount(1)
        ->and($res->json('data.0.title'))->toBe('Unidade criada')
        ->and(collect($res->json('data.0.changes'))->firstWhere('field', 'name'))
        ->toMatchArray(['label' => 'Nome', 'from' => null, 'to' => 'Praia'])
        ->and(collect($res->json('meta.categories'))->pluck('key')->all())->toContain('units', 'team');

    $this->getJson(api($org, '/audit-logs?category=nada'))->assertStatus(422);
});
