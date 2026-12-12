<?php

use App\Domain\Access\SystemRole;
use App\Support\PrivateStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

/** JPEG com um bloco EXIF contendo um "segredo" (simula GPS e aparelho). */
function jpegWithExif(int $w = 800, int $h = 600): UploadedFile
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 30, 40));
    ob_start();
    imagejpeg($img);
    $jpeg = (string) ob_get_clean();
    $payload = "Exif\0\0SEGREDO-GPS-23.5505S-46.6333W-iPhone";
    $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

    return UploadedFile::fake()->createWithContent('foto.jpg', "\xFF\xD8".$app1.substr($jpeg, 2));
}

it('regrava a foto sem metadados, quadrada em 512 px, e serve só com link assinado (P1–P3)', function () {
    ['owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA);
    $url = $this->post('/api/v1/me/photo', ['photo' => jpegWithExif()], ['Accept' => 'application/json'])->assertOk()->json('data.photo_url');
    expect($url)->toStartWith('/api/v1/photos/')->toContain('signature=');

    $owner->refresh();
    $stored = Storage::disk(PrivateStorage::diskName())->get($owner->photo_path);
    expect($stored)->not->toContain('SEGREDO')->not->toContain('Exif');
    [$w, $h] = getimagesizefromstring((string) $stored);
    expect([$w, $h])->toBe([512, 512]);

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get('/api/v1/photos/'.$owner->id)->assertForbidden(); // sem assinatura
    $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();

    $this->getJson('/api/v1/me')->assertJsonPath('data.user.photo_visibility', 'team')->assertJsonPath('data.user.photo_url', $url);
    expect(json_encode($this->getJson('/api/v1/me')->json()))->not->toContain('photos/'.$owner->id.'/'); // caminho interno nunca sai
});

it('recusa SVG e arquivo que não é imagem; trocar e remover apagam o arquivo anterior (P1, P4)', function () {
    ['owner' => $owner] = makeOrganization();
    $this->actingAs($owner)->withHeaders(SPA);
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->createWithContent('x.svg', '<svg onload="alert(1)"/>')], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('p.png', 64, 64)], ['Accept' => 'application/json'])->assertUnprocessable();

    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('a.png', 300, 300)], ['Accept' => 'application/json'])->assertOk();
    $first = $owner->refresh()->photo_path;
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('b.png', 300, 400)], ['Accept' => 'application/json'])->assertOk();
    Storage::disk(PrivateStorage::diskName())->assertMissing($first);
    $second = $owner->refresh()->photo_path;

    $this->deleteJson('/api/v1/me/photo')->assertOk()->assertJsonPath('data.photo_url', null);
    Storage::disk(PrivateStorage::diskName())->assertMissing($second);
});

it('a foto aparece na fila para a equipe e o membro vê a foto do colega', function () {
    $s = agendaScenario();
    $barber = makeMember($s['org'], SystemRole::Professional);
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($barber, $s['org'])->id])->assertOk();
    $this->actingAs($barber);
    $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('j.jpg', 400, 400)], ['Accept' => 'application/json'])->assertOk();

    $this->actingAs($s['owner']);
    $joao = collect($this->getJson(api($s['org'], '/queue?unit_id='.$s['unit']->id))->json('data.professionals'))->firstWhere('id', $s['joao']);
    expect($joao['photo_url'])->toContain('signature=');
    $this->patchJson('/api/v1/me/photo', ['visibility' => 'everyone'])->assertUnprocessable();
});
