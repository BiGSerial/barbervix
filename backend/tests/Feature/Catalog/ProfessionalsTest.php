<?php

use App\Domain\Access\SystemRole;
use App\Models\Organization;
use App\Models\User;

function service(Organization $org, User $owner, string $name = 'Corte', int $duration = 30): string
{
    return test()->actingAs($owner)->withHeaders(SPA)
        ->postJson(api($org, '/services'), ['name' => $name, 'duration_min' => $duration, 'price_cents' => 4000])
        ->json('data.id');
}

it('cadastra profissional com unidades, serviços e duração própria', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $corte = service($org, $owner);

    $this->postJson(api($org, '/professionals'), [
        'display_name' => 'João S.', 'unit_ids' => [$unit->id],
        'services' => [['service_id' => $corte, 'duration_min' => 25]],
    ])->assertCreated()
        ->assertJsonPath('data.services.0.duration_min', 25)
        ->assertJsonPath('data.units.0.name', 'Centro');

    $this->postJson(api($org, '/professionals'), ['display_name' => 'joão s.', 'unit_ids' => [$unit->id]])
        ->assertStatus(409)->assertJsonPath('error.code', 'professional_name_taken');
});

it('vincula a uma pessoa da equipe só uma vez', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $unit = makeUnit($org);
    $pro = makeMember($org, SystemRole::Professional);
    $membership = membershipOf($pro, $org);

    $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/professionals'), [
        'display_name' => 'Carlos', 'unit_ids' => [$unit->id], 'membership_id' => $membership->id,
    ])->assertCreated()->assertJsonPath('data.member.id', $membership->id);

    $this->postJson(api($org, '/professionals'), [
        'display_name' => 'Outro', 'unit_ids' => [$unit->id], 'membership_id' => $membership->id,
    ])->assertStatus(409)->assertJsonPath('error.code', 'membership_taken');
});

it('não aceita unidade de outra organização nem fora do acesso', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    ['org' => $other] = makeOrganization('Outra');
    $foreign = makeUnit($other, 'Longe');

    $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/professionals'), [
        'display_name' => 'Ana', 'unit_ids' => [$foreign->id],
    ])->assertStatus(422)->assertJsonPath('error.code', 'unit_not_found');
});

it('gerente restrito não vê profissional só de outra unidade', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $centro = makeUnit($org, 'Centro');
    $praia = makeUnit($org, 'Praia');
    $manager = makeMember($org, SystemRole::Manager, false, [$centro]);

    $id = $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/professionals'), [
        'display_name' => 'Só Praia', 'unit_ids' => [$praia->id],
    ])->json('data.id');

    $this->actingAs($manager)->getJson(api($org, '/professionals'))->assertJsonCount(0, 'data');
    $this->patchJson(api($org, "/professionals/{$id}"), ['display_name' => 'Xavier'])->assertNotFound();
});
