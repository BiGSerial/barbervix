<?php

use App\Actions\Documents\ManageDocuments;
use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Document;
use App\Support\PrivateStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Comprovantes e documentos (1.27). */
function pdfFile(string $name = 'recibo.pdf', string $extra = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj{$extra}\n%%EOF");
}

function aBill(array $s): string
{
    return test()->postJson(api($s['org'], '/finance/bills'), [
        'unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => 'Aluguel', 'amount_cents' => 3000, 'competence' => '2027-03', 'due_on' => '2027-03-10',
    ])->assertCreated()->json('data.id');
}

beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

it('anexa comprovante privado com hash, retenção e título sem CPF; download auditado e descarte com motivo', function () {
    $s = agendaScenario();
    $bill = aBill($s);
    $r = $this->post(api($s['org'], '/documents'), ['file' => pdfFile('Recibo 123.456.789-09 março.pdf'), 'kind' => 'receipt', 'attachable_type' => 'bill', 'attachable_id' => $bill])
        ->assertCreated()->json('data');
    expect($r['title'])->toBe('Recibo documento março')->and($r['competence_label'])->toBe('03/2027')
        ->and($r['retention_label'])->toBe('31/12/2032')->and($r['allowed_actions'])->toBe(['download', 'discard'])
        ->and(strlen($r['sha256']))->toBe(64);
    $doc = inOrg($s['org'], fn () => Document::query()->findOrFail($r['id']));
    expect($doc->path)->not->toContain('Recibo')->and($doc->unit_id)->toBe($s['unit']->id);
    Storage::disk(PrivateStorage::diskName())->assertExists($doc->path);

    $this->post(api($s['org'], '/documents'), ['file' => pdfFile('outro nome.pdf'), 'kind' => 'receipt', 'attachable_type' => 'bill', 'attachable_id' => $bill])
        ->assertStatus(409)->assertJsonPath('error.code', 'document_duplicate');

    $dl = $this->get(api($s['org'], "/documents/{$r['id']}/download"))->assertOk();
    expect($dl->headers->get('content-disposition'))->toContain('attachment')->and($dl->headers->get('x-content-type-options'))->toBe('nosniff');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'document.downloaded')->count()))->toBe(1);

    $this->getJson(api($s['org'], "/documents?attachable_type=bill&attachable_id={$bill}"))->assertOk()->assertJsonCount(1, 'data');
    $this->postJson(api($s['org'], "/documents/{$r['id']}/discard"), ['reason' => 'Arquivo errado'])->assertOk()->assertJsonPath('data.discarded', true);
    $this->getJson(api($s['org'], "/documents?attachable_type=bill&attachable_id={$bill}"))->assertJsonCount(0, 'data');

    $this->travel(31)->days();
    expect(inOrg($s['org'], fn () => app(ManageDocuments::class)->purge()))->toBe(1);
    Storage::disk(PrivateStorage::diskName())->assertMissing($doc->path);
    $this->get(api($s['org'], "/documents/{$r['id']}/download"))->assertNotFound();
});

it('quarentena: decide o tipo pelo conteúdo e recusa conteúdo ativo, XXE e tamanho', function () {
    $s = agendaScenario();
    $up = fn (UploadedFile $f) => $this->post(api($s['org'], '/documents'), ['file' => $f, 'kind' => 'other'], ['Accept' => 'application/json']);
    $up(UploadedFile::fake()->createWithContent('nota.pdf', "MZ\x90\0binario"))->assertStatus(422)->assertJsonPath('error.code', 'file_type_not_allowed');
    $up(UploadedFile::fake()->createWithContent('foto.png', "%PDF-1.4\nx"))->assertStatus(422)->assertJsonPath('error.code', 'file_type_mismatch');
    $up(pdfFile('a.pdf', '/OpenAction<</S/JavaScript/JS(app.alert(1))>>'))->assertStatus(422)->assertJsonPath('error.code', 'file_unsafe');
    $up(UploadedFile::fake()->createWithContent('n.xml', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'))->assertStatus(422)->assertJsonPath('error.code', 'file_unsafe');
    $up(UploadedFile::fake()->createWithContent('extrato.ofx', "OFXHEADER:100\nDATA:OFXSGML\n<OFX></OFX>"))->assertCreated()->assertJsonPath('data.extension', 'ofx');
    $up(UploadedFile::fake()->createWithContent('planilha.csv', "data;valor\n01/03/2027;10,00\n"))->assertCreated();
    $up(UploadedFile::fake()->create('grande.pdf', 11 * 1024))->assertStatus(422);
});

it('isola por organização, unidade e permissão sem revelar o documento', function () {
    $s = agendaScenario();
    $bill = aBill($s);
    $id = $this->post(api($s['org'], '/documents'), ['file' => pdfFile(), 'kind' => 'receipt', 'attachable_type' => 'bill', 'attachable_id' => $bill])->assertCreated()->json('data.id');

    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], '/documents'))->assertForbidden();
    $this->actingAs($cashier)->get(api($s['org'], "/documents/{$id}/download"))->assertNotFound();

    $other = makeUnit($s['org'], 'Outra');
    $manager = makeMember($s['org'], SystemRole::Manager, false, [$other]);
    $this->actingAs($manager)->getJson(api($s['org'], '/documents'))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($manager)->get(api($s['org'], "/documents/{$id}/download"))->assertNotFound();
    $this->actingAs($manager)->post(api($s['org'], '/documents'), ['file' => pdfFile('x.pdf'), 'kind' => 'receipt', 'attachable_type' => 'bill', 'attachable_id' => $bill], ['Accept' => 'application/json'])->assertNotFound();

    ['org' => $org2, 'owner' => $o2] = makeOrganization('Outra barbearia');
    makeUnit($org2);
    $this->actingAs($o2)->get(api($org2, "/documents/{$id}/download"))->assertNotFound();
});
