<?php

use App\Support\Tenancy\Subdomain;
use Illuminate\Support\Facades\DB;

/** ADR-0008: o endereço só identifica a barbearia; desconhecido não revela nada. */
function site(string $host): array
{
    return test()->getJson('http://'.$host.'/api/v1/site')->assertOk()->json('data');
}

it('valida o formato, palavras reservadas e endereço em uso', function () {
    ['org' => $org] = makeOrganization();
    $org->forceFill(['subdomain' => 'navalha'])->save();
    expect(Subdomain::problem('ab'))->not->toBeNull()
        ->and(Subdomain::problem('-navalha'))->not->toBeNull()
        ->and(Subdomain::problem('nav--alha'))->not->toBeNull()
        ->and(Subdomain::problem('Admin'))->toBe('Este endereço é reservado.')
        ->and(Subdomain::problem('navalha'))->toBe('Este endereço já está em uso.')
        ->and(Subdomain::problem('navalha', $org))->toBeNull()
        ->and(Subdomain::problem('barbearia-do-ze'))->toBeNull();
});

it('o endereço mostra só a marca pública; desconhecido, outro domínio ou suspenso não revelam dados', function () {
    ['org' => $org] = makeOrganization('Navalha de Ouro');
    $org->forceFill(['subdomain' => 'navalha'])->save();

    $d = site('navalha.barbervix.com.br');
    expect($d)->toMatchArray(['found' => true, 'available' => true])->and($d['organization']['name'])->toBe('Navalha de Ouro')
        ->and(array_keys($d['organization']))->toBe(['id', 'name', 'palette', 'logo_url']);
    expect(site('outra.barbervix.com.br'))->toBe(['found' => false])
        ->and(site('navalha.exemplo.com'))->toBe(['found' => false])
        ->and(site('a.b.barbervix.com.br'))->toBe(['found' => false]);

    $org->forceFill(['db_status' => 'suspended'])->save();
    expect(site('navalha.barbervix.com.br'))->toMatchArray(['found' => true, 'available' => false]);

    // endereço antigo reservado redireciona para o novo por 90 dias
    $org->forceFill(['db_status' => 'ready', 'subdomain' => 'navalha-ouro'])->save();
    DB::table('reserved_subdomains')->insert(['subdomain' => 'navalha', 'organization_id' => $org->id, 'until' => now()->addDays(90)]);
    expect(site('navalha.barbervix.com.br')['canonical_host'])->toBe('navalha-ouro.barbervix.com.br');
    expect(Subdomain::problem('navalha'))->toBe('Este endereço já está em uso.');
});
