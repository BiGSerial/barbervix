<?php

use App\Actions\Demo\RestoreDemo;
use App\Actions\Organizations\CreateOrganization;
use App\Domain\Access\SystemRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** ADR-0008 (fase S2): com bancos separados, a operação de cada barbearia vive só no banco dela. */
beforeEach(function () {
    config(['tenancy.databases' => true]);
});

afterEach(function () {
    Tenancy::reset();
    foreach (Organization::query()->whereNotNull('database_name')->orWhereIn('db_status', ['failed', 'provisioning'])->get() as $org) {
        try {
            app(TenantDatabase::class)->drop($org);
        } catch (Throwable) {
            // já apagado
        }
    }
});

/** Conta numa tabela do banco da barbearia. */
function inTenant(Organization $org, string $table): int
{
    return Tenancy::run($org, fn () => DB::table($table)->count());
}

it('provisiona com admin CREATEROLE sem herdar nem delegar privilégios do tenant', function () {
    $central = DB::connection();
    $pgsqlConfig = config('database.connections.pgsql');
    $adminPdo = new \\PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $pgsqlConfig['host'], $pgsqlConfig['port'], $pgsqlConfig['database']),
        $pgsqlConfig['username'],
        $pgsqlConfig['password'],
        $pgsqlConfig['options'] ?? [],
    );
    $adminUsername = 'bv_test_provisioner_'.bin2hex(random_bytes(5));
    $adminPassword = bin2hex(random_bytes(16));
    $quotedPassword = $adminPdo->quote($adminPassword);
    // Role DDL must commit outside the test's central-database transaction so a new
    // PostgreSQL connection can authenticate as this provisioner.
    $adminPdo->exec("CREATE ROLE \\"{$adminUsername}\\" LOGIN CREATEDB CREATEROLE PASSWORD {$quotedPassword}");

    $originalAdmin = config('tenancy.admin');
    config(['tenancy.admin' => array_merge($originalAdmin, [
        'username' => $adminUsername,
        'password' => $adminPassword,
        'database' => 'postgres',
    ])]);
    DB::purge('tenant_admin');
    DB::purge('tenant_admin_db');

    $org = Organization::create([
        'name' => 'Provisionamento com CREATEROLE',
        'slug' => 'provisionamento-createrole-'.bin2hex(random_bytes(4)),
        'status' => Organization::STATUS_ACTIVE,
    ]);
    $org->forceFill(['db_status' => 'provisioning'])->save();

    try {
        app(TenantDatabase::class)->provision($org);

        $tenantRole = TenantDatabase::nameFor($org);
        $grant = $central->selectOne(
            'SELECT am.admin_option, am.inherit_option, am.set_option
             FROM pg_auth_members am
             JOIN pg_roles granted ON granted.oid = am.roleid
             JOIN pg_roles member ON member.oid = am.member
             JOIN pg_roles grantor ON grantor.oid = am.grantor
             WHERE granted.rolname = ? AND member.rolname = ? AND grantor.rolname = ?',
            [$tenantRole, $adminUsername, $adminUsername],
        );
        expect($grant)->not->toBeNull()
            ->and((bool) $grant->set_option)->toBeTrue()
            ->and((bool) $grant->inherit_option)->toBeFalse()
            ->and((bool) $grant->admin_option)->toBeFalse();

        $extensionOwner = DB::connection(TenantDatabase::CONNECTION)->selectOne(
            "SELECT owner.rolname FROM pg_extension extension JOIN pg_roles owner ON owner.oid = extension.extowner WHERE extension.extname = 'btree_gist'"
        )?->rolname;
        expect($extensionOwner)->toBe($tenantRole);
    } finally {
        config(['tenancy.admin' => $originalAdmin]);
        DB::purge('tenant_admin');
        DB::purge('tenant_admin_db');
        DB::purge(TenantDatabase::CONNECTION);
        $tenantRole = TenantDatabase::nameFor($org);
        $adminPdo->query("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '".$tenantRole."' AND pid <> pg_backend_pid()");
        $adminPdo->exec("DROP DATABASE IF EXISTS \\"{$tenantRole}\\"");
        $adminPdo->exec("DROP ROLE IF EXISTS \\"{$tenantRole}\\"");
        $adminPdo->exec("DROP ROLE IF EXISTS \\"{$adminUsername}\\"");
    }
});

it('cria a barbearia no próprio banco; a operação fica lá e o central só guarda registro e contas', function () {
    $s = agendaScenario();
    $org = $s['org']->refresh();
    expect($org->db_status)->toBe('ready')->and($org->subdomain)->toBe('barbearia-teste');

    $me = $this->actingAs($s['owner'])->getJson('/api/v1/me')->assertOk()->json('data.organizations');
    expect($me)->toHaveCount(1)->and($me[0]['id'])->toBe($org->id)->and($me[0]['role']['key'])->toBe('owner');

    $services = $this->getJson(api($org, '/services'))->assertOk()->json('data');
    expect(collect($services)->pluck('name')->all())->toContain('Corte', 'Barba');

    $central = Tenancy::centralDb();
    expect($central->table('services')->count())->toBe(0)
        ->and($central->table('units')->count())->toBe(0)
        ->and($central->table('audit_logs')->count())->toBe(0)
        ->and(inTenant($org, 'services'))->toBe(2)
        ->and(inTenant($org, 'audit_logs'))->toBeGreaterThan(0)
        ->and($central->table('organization_user')->where('organization_id', $org->id)->value('status'))->toBe('active');
});

it('o espelho de perfil no banco da barbearia não tem e-mail nem senha e acompanha o nome', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $mirror = Tenancy::run($org, fn () => DB::table('users')->where('id', $owner->id)->first());
    expect($mirror->mirror)->toBeTrue()->and($mirror->email)->toBeNull()->and($mirror->email_hash)->toBeNull()
        ->and($mirror->password)->toBeNull()->and($mirror->name)->toBe('Dono');

    $owner->update(['name' => 'Dono Novo']);
    expect(Tenancy::run($org, fn () => DB::table('users')->where('id', $owner->id)->value('name')))->toBe('Dono Novo');

    // no central, conta sem senha não entra (só espelho pode)
    expect(fn () => DB::transaction(fn () => DB::table('users')->insert(['id' => (string) str()->uuid(), 'name' => 'X', 'status' => 'active'])))
        ->toThrow(QueryException::class);
});

it('o índice central só evita abrir bancos: quem decide é o vínculo no banco da barbearia', function () {
    ['org' => $a, 'owner' => $ownerA] = makeOrganization('Barbearia A');
    ['org' => $b] = makeOrganization('Barbearia B');

    $this->actingAs($ownerA)->getJson(api($b, '/units'))->assertNotFound();
    // índice adulterado dizendo que A participa de B: continua 404
    Tenancy::centralDb()->table('organization_user')->insert([
        'organization_id' => $b->id, 'user_id' => $ownerA->id, 'membership_id' => (string) str()->uuid(),
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->getJson(api($b, '/units'))->assertNotFound();
    expect($this->getJson('/api/v1/me')->json('data.organizations'))->toHaveCount(1);
    $this->getJson(api($a, '/units'))->assertOk();

    // barbearia suspensa: ninguém entra
    $a->forceFill(['db_status' => 'suspended'])->save();
    $this->getJson(api($a, '/units'))->assertNotFound();

    // o reindex tira do índice o vínculo que não existe
    $a->forceFill(['db_status' => 'ready'])->save();
    Artisan::call('barbervix:tenants-reindex');
    expect(Tenancy::centralDb()->table('organization_user')->where('organization_id', $b->id)->where('user_id', $ownerA->id)->exists())->toBeFalse();
});

it('convite: o índice leva o convite ao /me, e aceitar cria o vínculo no banco de quem convidou', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    ['owner' => $guest] = makeOrganization('Outra Barbearia', 'convidado@exemplo.com');
    $guest->forceFill(['password' => 'Senha12345'])->save();

    $role = inOrg($org, fn () => roleId($org, SystemRole::Cashier));
    $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/invitations'), [
        'name' => 'Convidado', 'email' => 'convidado@exemplo.com', 'role_id' => $role, 'all_units' => true,
    ])->assertCreated();
    expect(Tenancy::centralDb()->table('invitation_index')->where('organization_id', $org->id)->count())->toBe(1);

    $invites = $this->actingAs($guest)->getJson('/api/v1/me')->assertOk()->json('data.invitations');
    expect($invites)->toHaveCount(1);
    $this->postJson("/api/v1/me/invitations/{$invites[0]['id']}/accept")->assertOk();

    $orgs = collect($this->getJson('/api/v1/me')->json('data.organizations'))->pluck('id');
    expect($orgs)->toContain($org->id)->and($this->getJson('/api/v1/me')->json('data.invitations'))->toBe([]);
    $this->getJson(api($org, '/units'))->assertOk();

    // busca por e-mail na equipe: o e-mail está só no central
    $found = $this->actingAs($owner)->getJson(api($org, '/members?q=convidado@exemplo.com'))->assertOk()->json('data');
    expect($found)->toHaveCount(1);
});

it('TV e rotas públicas acham a barbearia pelo endereço; sem endereço conhecido, 404', function () {
    $s = agendaScenario();
    $display = $this->postJson(api($s['org'], '/displays'), ['unit_id' => $s['unit']->id, 'name' => 'TV'])->assertCreated()->json('data.id');
    $code = $this->postJson(api($s['org'], "/displays/{$display}/pairing"))->assertOk()->json('data.code');

    $this->postJson('http://outra.barbervix.com.br/api/v1/tv/pair', ['code' => $code])->assertNotFound();
    $this->postJson('/api/v1/tv/pair', ['code' => $code])->assertNotFound();
    $token = $this->postJson('http://barbearia-teste.barbervix.com.br/api/v1/tv/pair', ['code' => $code])->assertCreated()->json('data.token');
    $this->withToken($token)->getJson('http://barbearia-teste.barbervix.com.br/api/v1/tv/state')->assertOk();
});

it('comandos agendados e migrations passam por todas as barbearias', function () {
    makeOrganization('Barbearia A');
    makeOrganization('Barbearia B');
    expect(Artisan::call('barbervix:prune-invitations'))->toBe(0)
        ->and(Artisan::call('barbervix:prune-time-off'))->toBe(0);
    $this->artisan('barbervix:tenants-migrate')->expectsOutputToContain('2 banco(s), 0 com falha')->assertSuccessful();
    expect(User::query()->count())->toBe(2);
});

it('demonstração com banco próprio: o job cria o banco e já entrega o cenário (S4)', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 15:00:00', 'America/Sao_Paulo'));
    $result = app(CreateOrganization::class)('Demo Própria', 'Dono', 'demo-proprio@exemplo.com', 'demo-propria', true);
    $org = $result['organization']->refresh();
    expect($org->db_status)->toBe('ready')->and($org->demo)->toBeTrue();
    expect(inTenant($org, 'tabs'))->toBeGreaterThan(40)
        ->and(Tenancy::centralDb()->table('tabs')->count())->toBe(0);

    app(RestoreDemo::class)($org, $result['owner']);
    expect(inTenant($org, 'units'))->toBe(1);
});
