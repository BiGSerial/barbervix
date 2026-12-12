<?php

use App\Support\PrivateStorage;
use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

it('proprietário altera nome de exibição e cor, com auditoria', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();

    $this->actingAs($owner)->withHeaders(SPA)
        ->patchJson(api($org, '/branding'), ['display_name' => '  Navalha de Ouro ', 'brand_color' => '#e11d48'])
        ->assertOk()
        ->assertJsonPath('data.display_name', 'Navalha de Ouro')
        ->assertJsonPath('data.color', '#E11D48')
        ->assertJsonStructure(['data' => ['palette' => ['base', 'on_base', 'text_light', 'text_dark']]]);

    expect(inOrg($org, fn () => AuditLog::query()->where('action', 'organization.branding_updated')->count()))->toBe(1);

    $this->getJson('/api/v1/me')->assertJsonPath('data.organizations.0.name', 'Navalha de Ouro')
        ->assertJsonPath('data.organizations.0.branding.color', '#E11D48');
});

it('somente quem gerencia a organização altera a marca', function () {
    ['org' => $org] = makeOrganization();
    $manager = makeMember($org, SystemRole::Manager);

    $this->actingAs($manager)->withHeaders(SPA)
        ->patchJson(api($org, '/branding'), ['brand_color' => '#000000'])->assertForbidden();
    $this->postJson(api($org, '/branding/logo'), ['logo' => UploadedFile::fake()->image('l.png', 100, 100)])->assertForbidden();
    $this->postJson(api($org, '/branding/preview'), ['brand_color' => '#000000'])->assertForbidden();
});

it('recusa cor inválida', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();

    $this->actingAs($owner)->withHeaders(SPA)
        ->patchJson(api($org, '/branding'), ['brand_color' => 'vermelho'])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('regrava o logo como PNG limpo, serve só para a organização e remove o anterior', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();
    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra');

    $this->actingAs($owner)->withHeaders(SPA)
        ->post(api($org, '/branding/logo'), ['logo' => UploadedFile::fake()->image('logo.jpg', 1200, 600)], ['Accept' => 'application/json'])
        ->assertOk();

    $org->refresh();
    $first = $org->logo_path;
    expect($first)->toEndWith('.png');
    $info = getimagesizefromstring(Storage::disk(PrivateStorage::diskName())->get($first));
    expect($info['mime'])->toBe('image/png')->and($info[0])->toBe(512)->and($info[1])->toBe(256);

    $logo = $this->get(api($org, '/branding/logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($logo->headers->get('Cache-Control'))->toContain('immutable')->toContain('private');
    // JSON da API continua sem cache.
    expect($this->getJson(api($org, '/branding'))->headers->get('Cache-Control'))->toContain('no-store');

    $this->post(api($org, '/branding/logo'), ['logo' => UploadedFile::fake()->image('novo.png', 200, 200)], ['Accept' => 'application/json'])->assertOk();
    Storage::disk(PrivateStorage::diskName())->assertMissing($first);

    $this->deleteJson(api($org, '/branding/logo'))->assertOk()->assertJsonPath('data.logo_url', null);
    expect(Storage::disk(PrivateStorage::diskName())->allFiles())->toBe([]);

    // Outra organização não acessa o logo desta.
    $this->actingAs($otherOwner)->get(api($org, '/branding/logo'))->assertNotFound();
});

it('recusa SVG e arquivos que não são imagem', function () {
    ['org' => $org, 'owner' => $owner] = makeOrganization();

    $this->actingAs($owner)->withHeaders(SPA)
        ->post(api($org, '/branding/logo'), ['logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg onload="alert(1)"/>')], ['Accept' => 'application/json'])
        ->assertStatus(422);
    $this->post(api($org, '/branding/logo'), ['logo' => UploadedFile::fake()->createWithContent('x.png', 'não é imagem')], ['Accept' => 'application/json'])
        ->assertStatus(422);
});
