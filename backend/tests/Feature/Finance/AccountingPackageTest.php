<?php

use App\Domain\Access\SystemRole;
use App\Models\AccountingExport;
use App\Models\AuditLog;
use App\Support\PrivateStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Pacote do contador (1.31). Relógio: 01/03/2027 08:00 em São Paulo; mês encerrado: fevereiro. */
beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

it('gera o ZIP da versão encerrada com manifesto, planilhas, PDF e comprovantes; link assinado e auditado', function () {
    $s = agendaScenario();
    $bank = $this->postJson(api($s['org'], '/finance/financial-accounts'), ['kind' => 'bank', 'name' => 'Banco', 'unit_id' => $s['unit']->id])->json('data');
    $this->postJson(api($s['org'], '/finance/ledger'), ['unit_id' => $s['unit']->id, 'financial_account_id' => $bank['id'], 'nature' => 'expense', 'amount_cents' => 12000,
        'occurred_on' => '2027-02-10', 'settled_on' => '2027-02-10', 'description' => '=CMD("calc")'])->assertCreated();
    $this->post(api($s['org'], '/documents'), ['file' => UploadedFile::fake()->createWithContent('nota.pdf', "%PDF-1.4\n%%EOF"), 'kind' => 'invoice', 'unit_id' => $s['unit']->id, 'competence' => '2027-02'],
        ['Accept' => 'application/json'])->assertCreated();
    $q = '?fiscal_entity_id=none&month=2027-02';
    $this->postJson(api($s['org'], '/accounting/exports'), ['fiscal_entity_id' => 'none', 'month' => '2027-02'])->assertStatus(409)->assertJsonPath('error.code', 'closing_not_locked');
    $this->postJson(api($s['org'], '/finance/closings/close'), ['fiscal_entity_id' => 'none', 'month' => '2027-02'])->assertOk();

    $export = $this->postJson(api($s['org'], '/accounting/exports'), ['fiscal_entity_id' => 'none', 'month' => '2027-02'])->assertCreated()->json('data');
    expect($export['status'])->toBe('ready')->and($export['download_url'])->toContain('signature=');
    // pedir de novo devolve o mesmo pacote da mesma versão
    $this->postJson(api($s['org'], '/accounting/exports'), ['fiscal_entity_id' => 'none', 'month' => '2027-02'])->assertOk()->assertJsonPath('data.id', $export['id']);

    $res = $this->get($export['download_url'])->assertOk();
    expect($res->headers->get('content-type'))->toBe('application/zip');
    $model = inOrg($s['org'], fn () => AccountingExport::query()->findOrFail($export['id']));
    $zip = new ZipArchive;
    $zip->open(Storage::disk(PrivateStorage::diskName())->path($model->path));
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    expect($names)->toContain('dre.pdf', 'manifesto.json', 'LEIA-ME.txt', 'encerramento-v1.json', 'planilhas/lancamentos.csv', 'planilhas/pacote-2027-02.xlsx')
        ->and(collect($names)->first(fn ($n) => str_starts_with($n, 'comprovantes/')))->not->toBeNull();
    $manifest = json_decode($zip->getFromName('manifesto.json'), true);
    foreach ($manifest['files'] as $f) {
        expect(hash('sha256', $zip->getFromName($f['path'])))->toBe($f['sha256']);
    }
    $csv = $zip->getFromName('planilhas/lancamentos.csv');
    expect($csv)->toStartWith("\u{FEFF}")->toContain("'=CMD")->and($manifest['closing']['version'])->toBe(1);
    $zip->close();
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'accounting.export_downloaded')->count()))->toBe(1);

    // link adulterado ou vencido não serve; contador com permissão baixa; caixa não
    $this->get(str_replace('signature=', 'signature=x', $export['download_url']))->assertForbidden();
    $this->travel(16)->minutes();
    $this->get($export['download_url'])->assertForbidden();
    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], '/accounting/exports'.$q))->assertForbidden();
    $accountant = makeMember($s['org'], SystemRole::Accountant);
    $fresh = $this->actingAs($accountant)->getJson(api($s['org'], '/accounting/exports'.$q))->assertOk()->json('data.0.download_url');
    $this->actingAs($accountant)->get($fresh)->assertOk();

    // vencido: removido pela rotina
    $this->travel(31)->days();
    $this->artisan('barbervix:exports-purge')->assertSuccessful();
    Storage::disk(PrivateStorage::diskName())->assertMissing($model->path);
});
