<?php

use App\Support\PrivateStorage;
use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\DisplayPromotion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

/** TV pareada na unidade do cenário; devolve o token. */
function promoTv(array $s): string
{
    $display = test()->postJson(api($s['org'], '/displays'), ['unit_id' => $s['unit']->id, 'name' => 'TV'])->assertCreated()->json('data.id');
    $code = test()->postJson(api($s['org'], "/displays/{$display}/pairing"))->assertOk()->json('data.code');

    return test()->postJson('/api/v1/tv/pair', ['code' => $code])->assertCreated()->json('data.token');
}

function promoState(string $token): array
{
    return test()->withToken($token)->getJson('/api/v1/tv/state')->assertOk()->json('data');
}

function promo(array $s, array $data = []): array
{
    return test()->postJson(api($s['org'], '/display-promotions'), $data + ['unit_id' => null, 'title' => 'Corte + barba', 'highlight' => 'R$ 70,00'])
        ->assertCreated()->json('data');
}

it('cadastra promoção com período, imagem regravada e audita; a TV mostra só as válidas da unidade', function () {
    $s = agendaScenario();
    $token = promoTv($s);
    $other = makeUnit($s['org'], 'Praia');

    $now = promo($s, ['body' => 'De segunda a quinta']);
    promo($s, ['title' => 'Futura', 'starts_on' => '2027-03-10']);
    promo($s, ['title' => 'Vencida', 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-28']);
    promo($s, ['title' => 'Só na Praia', 'unit_id' => $other->id]);
    $paused = promo($s, ['title' => 'Pausada']);
    $this->patchJson(api($s['org'], "/display-promotions/{$paused['id']}"), ['status' => 'inactive'])->assertOk()->assertJsonPath('data.situation', 'paused');

    $this->postJson(api($s['org'], "/display-promotions/{$now['id']}/image"), ['image' => UploadedFile::fake()->image('promo.png', 1200, 800)])
        ->assertOk()->assertJsonPath('data.has_image', true);

    $state = promoState($token);
    expect(array_column($state['promotions'], 'title'))->toBe(['Corte + barba'])
        ->and($state['promotions'][0])->toMatchArray(['body' => 'De segunda a quinta', 'highlight' => 'R$ 70,00'])
        ->and($state['promotion_seconds'])->toBe(DisplayPromotion::SLIDE_SECONDS);

    $image = $this->withToken($token)->get('/api/v1'.$state['promotions'][0]['image'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect(substr((string) $image->streamedContent(), 0, 2))->toBe("\xFF\xD8");
    $future = inOrg($s['org'], fn () => DisplayPromotion::query()->where('title', 'Futura')->value('id'));
    $this->withToken($token)->get("/api/v1/tv/promotions/{$future}/image")->assertNotFound(); // PR5: fora do período

    $list = $this->getJson(api($s['org'], '/display-promotions'))->assertOk()->json('data');
    expect(collect($list)->pluck('situation', 'title')->all())->toMatchArray(['Futura' => 'scheduled', 'Vencida' => 'ended', 'Pausada' => 'paused', 'Corte + barba' => 'showing']);

    $this->deleteJson(api($s['org'], "/display-promotions/{$now['id']}"))->assertNoContent();
    expect(Storage::disk(PrivateStorage::diskName())->allFiles('promotions'))->toBe([]);
    $actions = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'like', 'display_promotion.%')->pluck('action')->all());
    expect($actions)->toContain('display_promotion.created', 'display_promotion.updated', 'display_promotion.image_changed', 'display_promotion.deleted');
});

it('valida promoção: período invertido, limite de ativas, permissão e isolamento', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/display-promotions'), ['unit_id' => null, 'title' => 'X', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-01'])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['title']]]);
    $this->postJson(api($s['org'], '/display-promotions'), ['unit_id' => null, 'title' => 'Inverso', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-01'])
        ->assertStatus(422)->assertJsonPath('error.fields.ends_on.0', 'O fim precisa ser no mesmo dia ou depois do início.');

    foreach (range(1, DisplayPromotion::MAX_ACTIVE) as $i) {
        promo($s, ['title' => "Promo {$i}"]);
    }
    $this->postJson(api($s['org'], '/display-promotions'), ['unit_id' => null, 'title' => 'Demais'])->assertStatus(422)->assertJsonPath('error.code', 'too_many_promotions');
    $this->postJson(api($s['org'], '/display-promotions'), ['unit_id' => null, 'title' => 'Pausada', 'status' => 'inactive'])->assertCreated();

    $reception = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($reception)->getJson(api($s['org'], '/display-promotions'))->assertForbidden();
    $this->actingAs($reception)->postJson(api($s['org'], '/display-promotions'), ['unit_id' => null, 'title' => 'Nada'])->assertForbidden();

    // Gerente de uma unidade só: não cria para "todas" nem vê promoção de outra unidade.
    $praia = makeUnit($s['org'], 'Praia');
    $manager = makeMember($s['org'], SystemRole::Manager, allUnits: false, units: [$s['unit']]);
    $this->actingAs($manager)->postJson(api($s['org'], '/display-promotions'), ['unit_id' => null, 'title' => 'Geral', 'status' => 'inactive'])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['unit_id']]]);
    $praiaPromo = inOrg($s['org'], fn () => DisplayPromotion::query()->create(['unit_id' => $praia->id, 'title' => 'Praia', 'status' => 'inactive']));
    $this->actingAs($manager)->patchJson(api($s['org'], "/display-promotions/{$praiaPromo->id}"), ['title' => 'Mexi'])->assertNotFound();

    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');
    $this->actingAs($otherOwner)->patchJson(api($other, "/display-promotions/{$praiaPromo->id}"), ['title' => 'Mexi'])->assertNotFound();
    $this->actingAs($otherOwner)->get(api($other, "/display-promotions/{$praiaPromo->id}/image"))->assertNotFound();
});

it('foto do cliente só com consentimento; a TV mostra só de quem foi chamado e a auditoria não leva nome', function () {
    $s = agendaScenario();
    at('09:00');
    $token = promoTv($s);
    $client = $this->postJson(api($s['org'], '/clients'), ['name' => 'Marcos Paulo Silva', 'phone' => '27988776655'])->assertCreated()->json('data.id');
    $photo = fn () => UploadedFile::fake()->image('rosto.jpg', 600, 800);

    $this->post(api($s['org'], "/clients/{$client}/photo"), ['photo' => $photo()], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('error.fields.consent.0', 'Marque que o cliente autorizou mostrar a foto no painel.');
    $this->post(api($s['org'], "/clients/{$client}/photo"), ['photo' => $photo(), 'consent' => '1'], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.photo.consent_label', 'Autorizada em 01/03/2027');
    $row = inOrg($s['org'], fn () => Client::query()->find($client));
    expect($row->photo_consent_by)->toBe($s['owner']->id)->and(Storage::disk(PrivateStorage::diskName())->allFiles('client-photos'))->toHaveCount(1);

    // Ainda não chamado: a TV não alcança a foto.
    $visit = $this->postJson(api($s['org'], '/visits'), ['unit_id' => $s['unit']->id, 'client_id' => $client])->assertCreated()->json('data.id');
    $this->withToken($token)->get("/api/v1/tv/calls/{$visit}/client-photo")->assertNotFound();

    callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk();
    $current = promoState($token)['current'];
    expect($current)->toMatchArray(['name' => 'Marcos S.', 'client_initials' => 'MS', 'professional_initials' => 'JS', 'professional_photo_url' => null])
        ->and($current['client_photo'])->toStartWith("/tv/calls/{$visit}/client-photo");
    $this->withToken($token)->get('/api/v1'.$current['client_photo'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    // Outra organização com TV própria não alcança a foto.
    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');
    $this->actingAs($otherOwner);
    $otherS = ['org' => $other, 'unit' => makeUnit($other)];
    $otherToken = promoTv($otherS);
    $this->withToken($otherToken)->get("/api/v1/tv/calls/{$visit}/client-photo")->assertNotFound();

    // Remover a foto retira o consentimento e apaga o arquivo.
    $this->actingAs($s['owner'])->deleteJson(api($s['org'], "/clients/{$client}/photo"))->assertOk()->assertJsonPath('data.photo', null);
    expect(Storage::disk(PrivateStorage::diskName())->allFiles('client-photos'))->toBe([])
        ->and(inOrg($s['org'], fn () => Client::query()->find($client)->photo_consent_at))->toBeNull()
        ->and(promoState($token)['current']['client_photo'])->toBeNull();
    $this->withToken($token)->get("/api/v1/tv/calls/{$visit}/client-photo")->assertNotFound();

    $logs = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'like', 'client.photo%')->get());
    expect($logs->pluck('action')->all())->toContain('client.photo_consented', 'client.photo_removed')
        ->and(json_encode($logs->toArray(), JSON_UNESCAPED_UNICODE))->not->toContain('Marcos')->not->toContain('client-photos/');

    $reception = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($reception)->post(api($s['org'], "/clients/{$client}/photo"), ['photo' => $photo(), 'consent' => '1'], ['Accept' => 'application/json'])->assertForbidden();
});
