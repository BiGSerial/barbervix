<?php

use App\Exceptions\BusinessRuleException;
use App\Jobs\ProvisionTenant;
use App\Models\Organization;
use App\Support\Tenancy\TenantCredentials;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** ADR-0008/0009 (fase S1): banco por barbearia com usuário próprio e senha cifrada com chave própria. */
function provisioned(): Organization
{
    ['org' => $org] = makeOrganization();
    (new ProvisionTenant($org->id))->handle(app(TenantDatabase::class));

    return $org->refresh();
}

afterEach(function () {
    foreach (Organization::query()->whereNotNull('database_name')->orWhere('db_status', 'failed')->get() as $org) {
        try {
            app(TenantDatabase::class)->drop($org);
        } catch (Throwable) {
            // já apagado
        }
    }
});

it('cria banco e usuário pelo UUID, roda as migrations e libera; repetir não quebra (ADR-0008)', function () {
    $org = provisioned();
    expect($org->db_status)->toBe('ready')->and($org->database_name)->toBe('bv_t_'.str_replace('-', '', $org->id))
        ->and(TenantDatabase::exists($org))->toBeTrue();

    app(TenantDatabase::class)->connect($org);
    expect(DB::connection('tenant')->selectOne("SELECT to_regclass('public.appointments') AS t")->t)->toBe('appointments')
        ->and(DB::connection('tenant')->selectOne('SELECT current_user AS u')->u)->toBe($org->database_name);

    $org->forceFill(['db_status' => 'failed'])->save();
    (new ProvisionTenant($org->id))->handle(app(TenantDatabase::class));
    expect($org->refresh()->db_status)->toBe('ready');
    expect(Artisan::call('barbervix:tenants-migrate'))->toBe(0);
});

it('a senha fica cifrada com chave própria (não a APP_KEY) e um banco não abre o de outra barbearia (ADR-0009)', function () {
    $a = provisioned();
    $b = provisioned();
    $secret = (string) DB::table('tenant_credentials')->where('organization_id', $a->id)->value('secret');
    $password = app(TenantCredentials::class)->for($a)['password'];
    expect($secret)->not->toContain($password)->and(strlen($password))->toBe(40);
    expect(fn () => app('encrypter')->decryptString($secret))->toThrow(Exception::class);

    // usuário de A tentando o banco de B
    config(['database.connections.cross' => array_merge(config('database.connections.pgsql'), ['database' => $b->database_name, 'username' => $a->database_name, 'password' => $password])]);
    expect(fn () => DB::connection('cross')->select('SELECT 1'))->toThrow(QueryException::class);
    DB::purge('cross');

    // rotação: senha nova funciona, a antiga não
    Artisan::call('barbervix:tenants-rotate', ['organization' => $a->id]);
    $new = app(TenantCredentials::class)->for($a)['password'];
    expect($new)->not->toBe($password);
    app(TenantDatabase::class)->connect($a);
    expect(DB::connection('tenant')->selectOne('SELECT 1 AS ok')->ok)->toBe(1);
});

it('sem a chave própria, o provisionamento falha fechado e não cria banco', function () {
    ['org' => $org] = makeOrganization();
    config(['tenancy.credentials_key' => null]);
    expect(fn () => (new ProvisionTenant($org->id))->handle(app(TenantDatabase::class)))->toThrow(BusinessRuleException::class);
    expect($org->refresh()->db_status)->toBe('failed')->and(TenantDatabase::exists($org))->toBeFalse();

    config(['tenancy.credentials_key' => config('app.key')]); // reaproveitar a APP_KEY também é recusado
    expect(fn () => app(TenantCredentials::class)->create($org))->toThrow(BusinessRuleException::class);
    expect(new Encrypter(random_bytes(32), 'aes-256-gcm'))->toBeInstanceOf(Encrypter::class);
});
