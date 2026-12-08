<?php

use App\Domain\Access\SystemRole;

it('salva preferências da pessoa e devolve no /me', function () {
    ['owner' => $owner] = makeOrganization();

    $this->actingAs($owner)->withHeaders(SPA)
        ->patchJson('/api/v1/me/preferences', ['theme' => 'dark', 'text_size' => 'large', 'start_page' => 'members'])
        ->assertOk()
        ->assertJsonPath('data.theme', 'dark')
        ->assertJsonPath('data.density', 'comfortable');

    $this->getJson('/api/v1/me')
        ->assertJsonPath('data.user.preferences.text_size', 'large')
        ->assertJsonPath('data.organizations.0.start_path', 'equipe');
});

it('recusa valores fora da lista', function () {
    ['owner' => $owner] = makeOrganization();

    $this->actingAs($owner)->withHeaders(SPA)
        ->patchJson('/api/v1/me/preferences', ['theme' => 'neon', 'start_page' => 'branding'])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['theme', 'start_page']]]);
});

it('menu e tela inicial respeitam as permissões de cada perfil', function () {
    ['org' => $org] = makeOrganization();
    $pro = makeMember($org, SystemRole::Professional);
    $pro->forceFill(['preferences' => ['start_page' => 'members']])->save();

    $res = $this->actingAs($pro)->withHeaders(SPA)->getJson('/api/v1/me')->assertOk();

    // Sem profissional vinculado: nem "Comissões" (gerência) nem "Meus ganhos" (1.14).
    expect(collect($res->json('data.organizations.0.navigation'))->pluck('key')->all())->toBe(['home', 'agenda', 'queue', 'tabs', 'services', 'professionals', 'time_blocks', 'units'])
        // Preferiu uma tela que não pode ver: cai na primeira disponível.
        ->and($res->json('data.organizations.0.start_path'))->toBe('inicio');
});

it('início mostra passo a passo só para quem pode agir', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    makeUnit($org);
    $pro = makeMember($org, SystemRole::Professional);

    $this->actingAs($owner)->withHeaders(SPA)->getJson(api($org, '/home'))
        ->assertOk()
        ->assertJsonPath('data.setup.total', 7)
        ->assertJsonPath('data.setup.completed', 1) // equipe já tem 2 pessoas
        ->assertJsonCount(6, 'data.quick_actions');

    $this->actingAs($pro)->getJson(api($org, '/home'))
        ->assertOk()
        ->assertJsonPath('data.setup.total', 0)
        ->assertJsonCount(0, 'data.quick_actions');
});

it('busca pessoas da equipe por nome e por e-mail exato', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization(ownerEmail: 'dono@exemplo.com');
    makeMember($org, SystemRole::Cashier)->forceFill(['name' => 'Joana Recepção'])->save();
    $viewer = makeMember($org, SystemRole::Viewer);

    $this->actingAs($owner)->withHeaders(SPA)
        ->getJson(api($org, '/members?q=joana'))->assertJsonCount(1, 'data');
    $this->getJson(api($org, '/members?q=DONO@exemplo.com'))->assertJsonCount(1, 'data');

    // Quem não vê e-mails também não busca por e-mail.
    $this->actingAs($viewer)->getJson(api($org, '/members?q=dono@exemplo.com'))->assertJsonCount(0, 'data');
});
