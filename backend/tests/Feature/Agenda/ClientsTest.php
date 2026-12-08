<?php

use App\Models\AuditLog;
use App\Models\Client;
use Illuminate\Support\Facades\DB;

it('cadastra cliente com telefone normalizado e cifrado', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $id = $this->actingAs($owner)->withHeaders(SPA)->postJson(api($org, '/clients'), ['name' => '  Ana   Souza ', 'phone' => '27 99999-1234'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Ana Souza')
        ->assertJsonPath('data.phone', '+5527999991234')
        ->assertJsonPath('data.phone_label', '(27) 99999-1234')
        ->json('data.id');

    $raw = DB::table('clients')->where('id', $id)->first();
    expect($raw->phone)->not->toContain('99999')->and($raw->phone_hash)->toHaveLength(64);

    $audit = inOrg($org, fn () => AuditLog::query()->where('action', 'client.created')->firstOrFail());
    expect(json_encode($audit->new_values))->not->toContain('99999');
});

it('recusa telefone inválido e devolve o cliente já existente', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA);
    $this->postJson(api($org, '/clients'), ['name' => 'Ana', 'phone' => '1234'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_phone');

    $id = $this->postJson(api($org, '/clients'), ['name' => 'Ana', 'phone' => '27999991234'])->json('data.id');
    $this->postJson(api($org, '/clients'), ['name' => 'Ana Paula', 'phone' => '+55 (27) 99999-1234'])
        ->assertStatus(409)->assertJsonPath('error.code', 'client_phone_taken')->assertJsonPath('error.details.client.id', $id);
});

it('busca por nome e por telefone exato', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA);
    $this->postJson(api($org, '/clients'), ['name' => 'Bruno Alves', 'phone' => '27988887777'])->assertCreated();
    $this->postJson(api($org, '/clients'), ['name' => 'Carla Dias'])->assertCreated();

    $this->getJson(api($org, '/clients?q=brun'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Bruno Alves');
    $this->getJson(api($org, '/clients?q=(27) 98888-7777'))->assertJsonCount(1, 'data');
    $this->getJson(api($org, '/clients?q=98888'))->assertJsonCount(0, 'data');
});

it('cliente de outra organização não aparece', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');
    $id = $this->actingAs($otherOwner)->withHeaders(SPA)->postJson(api($other, '/clients'), ['name' => 'Secreto'])->json('data.id');

    $this->actingAs($owner)->getJson(api($org, "/clients/{$id}"))->assertNotFound();
    expect(inOrg($org, fn () => Client::query()->count()))->toBe(0);
});
