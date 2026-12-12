<?php

use App\Models\Organization;
use App\Support\Links;

/** Links dos e-mails: com a regra de endereços ligada, sempre o endereço da barbearia (ou o da BarberVix). */
function linkOrg(string $subdomain = 'salaoteste'): Organization
{
    return (new Organization)->forceFill(['subdomain' => $subdomain]);
}

beforeEach(fn () => config(['tenancy.domain' => 'barbervix.com.br', 'tenancy.platform_host' => 'barbervix.com.br']));

it('produção: o link vai para o endereço da barbearia mesmo com FRONTEND_URL antigo ou de apresentação', function () {
    config(['tenancy.hosts' => true, 'app.frontend_url' => 'https://apresentacao.vixforge.com.br']);

    expect(Links::site(linkOrg(), '/entrar'))->toBe('https://salaoteste.barbervix.com.br/entrar')
        ->and(Links::app('/nova-senha/abc'))->toBe('https://barbervix.com.br/nova-senha/abc')
        ->and(Links::site(null, '/x'))->toBe('https://barbervix.com.br/x');
});

it('produção com FRONTEND_URL no endereço da BarberVix: mesmo resultado', function () {
    config(['tenancy.hosts' => true, 'app.frontend_url' => 'https://barbervix.com.br']);

    expect(Links::site(linkOrg(), '/convite/t'))->toBe('https://salaoteste.barbervix.com.br/convite/t');
});

it('desenvolvimento no mesmo domínio: mantém esquema e porta', function () {
    config(['tenancy.domain' => 'localhost', 'tenancy.platform_host' => 'localhost', 'tenancy.hosts' => true, 'app.frontend_url' => 'http://localhost:8088']);

    expect(Links::site(linkOrg('barbearia-demo'), '/entrar'))->toBe('http://barbearia-demo.localhost:8088/entrar')
        ->and(Links::app('/x'))->toBe('http://localhost:8088/x');
});

it('sem a regra de endereços e com o web fora do domínio: um endereço só (FRONTEND_URL)', function () {
    config(['tenancy.hosts' => false, 'app.frontend_url' => 'http://localhost:5173']);

    expect(Links::site(linkOrg(), '/entrar'))->toBe('http://localhost:5173/entrar');
});
