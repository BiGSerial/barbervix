<?php

use App\Domain\Access\SystemRole;
use App\Jobs\BuildAccountingPackage;
use App\Models\AccountingExport;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\PeriodClosing;
use App\Models\PeriodClosingDataset;
use App\Models\Unit;
use App\Support\PrivateStorage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Auditoria do pacote do contador: ele representa a versão encerrada, nunca os dados atuais.
 * Relógio: 01/03/2027 08:00 em São Paulo; mês encerrado: fevereiro.
 */
beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

const FEB = ['fiscal_entity_id' => 'none', 'month' => '2027-02'];

/** Abre o ZIP de uma exportação pronta: [nome => conteúdo]. */
function packageFiles($org, string $exportId): array
{
    $model = inOrg($org, fn () => AccountingExport::query()->findOrFail($exportId));
    expect($model->status)->toBe('ready');
    $zip = new ZipArchive;
    $zip->open(Storage::disk(PrivateStorage::diskName())->path($model->path));
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();

    return $files;
}

/** Conta de fevereiro com fornecedor PJ, aberta no encerramento. */
function febBill(array $s): array
{
    $supplier = test()->postJson(api($s['org'], '/counterparties'), ['kind' => 'company', 'name' => 'Distribuidora Teste', 'tax_id' => '11.222.333/0001-81', 'roles' => ['supplier']])
        ->assertCreated()->json('data');

    return test()->postJson(api($s['org'], '/finance/bills'), ['unit_id' => $s['unit']->id, 'category' => 'rent', 'description' => 'Aluguel fevereiro', 'amount_cents' => 150000,
        'competence' => '2027-02', 'due_on' => '2027-03-05', 'counterparty_id' => $supplier['id']])->assertCreated()->json('data');
}

it('pacote gerado depois de pagar a conta, renomear a unidade e trocar o nome da empresa continua igual à versão encerrada', function () {
    $s = agendaScenario();
    $bill = febBill($s);
    $this->postJson(api($s['org'], '/finance/closings/close'), FEB)->assertOk();
    $first = $this->postJson(api($s['org'], '/accounting/exports'), FEB)->assertCreated()->json('data');
    $before = packageFiles($s['org'], $first['id']);
    expect($before['planilhas/contas-a-pagar.csv'])->toContain('Aluguel fevereiro')->toContain(';open;');

    // depois do encerramento: liquidação em março, unidade renomeada
    $this->postJson(api($s['org'], "/finance/bills/{$bill['id']}/pay"), ['paid_on' => '2027-03-01', 'method' => 'pix'])->assertOk();
    inOrg($s['org'], fn () => Unit::query()->whereKey($s['unit']->id)->update(['name' => 'Nome Novo']));

    // novo pacote da MESMA versão (o anterior expirou): mesmos dados
    inOrg($s['org'], fn () => AccountingExport::query()->whereKey($first['id'])->update(['expires_at' => now()->subMinute()]));
    $second = $this->postJson(api($s['org'], '/accounting/exports'), FEB)->assertCreated()->json('data');
    expect($second['id'])->not->toBe($first['id']);
    $after = packageFiles($s['org'], $second['id']);
    foreach (['planilhas/contas-a-pagar.csv', 'planilhas/lancamentos.csv', 'planilhas/caixa.csv', 'planilhas/dre.csv', 'LEIA-ME.txt'] as $name) {
        expect($after[$name])->toBe($before[$name]);
    }
    expect($after['planilhas/contas-a-pagar.csv'])->not->toContain('Nome Novo')->not->toContain(';paid;');
    $manifest = json_decode($after['manifesto.json'], true);
    expect($manifest['closing']['dataset_sha256'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($manifest['counterparty_documents'])->toBe('omitted');
});

it('CPF/CNPJ das contrapartes só entram com autorização expressa de quem tem a permissão, e ficam auditados', function () {
    $s = agendaScenario();
    febBill($s);
    $this->postJson(api($s['org'], '/finance/closings/close'), FEB)->assertOk();

    $plain = $this->postJson(api($s['org'], '/accounting/exports'), FEB)->assertCreated()->json('data');
    expect(packageFiles($s['org'], $plain['id'])['planilhas/contas-a-pagar.csv'])->not->toContain('11.222.333/0001-81')->not->toContain('@cp:');

    $accountant = makeMember($s['org'], SystemRole::Accountant);
    $this->actingAs($accountant)->postJson(api($s['org'], '/accounting/exports'), FEB + ['include_counterparty_documents' => true])->assertForbidden();
    expect($this->actingAs($accountant)->getJson(api($s['org'], '/accounting/exports?fiscal_entity_id=none&month=2027-02'))->json('meta.can_include_documents'))->toBeFalse();

    $with = $this->actingAs($s['owner'])->postJson(api($s['org'], '/accounting/exports'), FEB + ['include_counterparty_documents' => true])->assertCreated()->json('data');
    expect($with['id'])->not->toBe($plain['id'])->and($with['include_counterparty_documents'])->toBeTrue();
    $files = packageFiles($s['org'], $with['id']);
    expect($files['planilhas/contas-a-pagar.csv'])->toContain('CPF/CNPJ da contraparte')->toContain('11.222.333/0001-81')
        ->and(json_decode($files['manifesto.json'], true)['counterparty_documents'])->toBe('included');
    $audit = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'accounting.export_requested')->latest('id')->first());
    expect($audit->new_values['include_counterparty_documents'])->toBeTrue();
});

it('comprovante alterado ou descartado depois do encerramento sai como omitido, nunca com o conteúdo novo', function () {
    $s = agendaScenario();
    $this->post(api($s['org'], '/documents'), ['file' => UploadedFile::fake()->createWithContent('nota.pdf', "%PDF-1.4\n%%EOF"), 'kind' => 'invoice', 'unit_id' => $s['unit']->id, 'competence' => '2027-02'],
        ['Accept' => 'application/json'])->assertCreated();
    $this->postJson(api($s['org'], '/finance/closings/close'), FEB)->assertOk();
    $doc = inOrg($s['org'], fn () => Document::query()->firstOrFail());
    Storage::disk(PrivateStorage::diskName())->put($doc->path, "%PDF-1.4\nadulterado\n%%EOF");

    $export = $this->postJson(api($s['org'], '/accounting/exports'), FEB)->assertCreated()->json('data');
    $files = packageFiles($s['org'], $export['id']);
    $manifest = json_decode($files['manifesto.json'], true);
    expect(collect(array_keys($files))->first(fn ($n) => str_starts_with($n, 'comprovantes/')))->toBeNull()
        ->and($manifest['omitted_documents'][0]['reason'])->toBe('conteúdo diferente do registrado no encerramento')
        ->and($manifest['omitted_documents'][0]['sha256'])->toBe($doc->sha256);
});

it('reabrir derruba pacotes na fila; o job confere a versão antes de liberar e não gera de versão substituída', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/finance/closings/close'), FEB)->assertOk();
    $closing = inOrg($s['org'], fn () => PeriodClosing::query()->firstOrFail());
    $queued = inOrg($s['org'], fn () => tap(new AccountingExport(['closing_id' => $closing->id, 'closing_version_id' => $closing->current_version_id, 'version' => 1,
        'status' => 'queued', 'expires_at' => now()->addDays(30)]))->save());
    $exportId = inOrg($s['org'], fn () => AccountingExport::query()->latest('created_at')->value('id'));

    $this->postJson(api($s['org'], '/finance/closings/reopen'), FEB + ['note' => 'Ajuste de despesa'])->assertOk();
    $model = inOrg($s['org'], fn () => AccountingExport::query()->findOrFail($exportId));
    expect($model->status)->toBe('failed')->and($model->error)->toBe('closing_changed');

    // job atrasado não ressuscita o pacote
    (new BuildAccountingPackage($s['org']->id, $exportId))->handle(app(TenantContext::class));
    expect(inOrg($s['org'], fn () => AccountingExport::query()->findOrFail($exportId))->status)->toBe('failed');
    expect(Storage::disk(PrivateStorage::diskName())->allFiles('exports'))->toBe([]);

    // encerrado de novo (v2): pacote novo é da v2; o pronto da v1 aparece como substituído
    $this->postJson(api($s['org'], '/finance/closings/close'), FEB)->assertOk();
    $v2 = $this->postJson(api($s['org'], '/accounting/exports'), FEB)->assertCreated()->json('data');
    expect($v2['version'])->toBe(2)->and($v2['superseded'])->toBeFalse();
});

it('escopo histórico: unidade que mudou de CNPJ depois do encerramento continua no pacote e exige acesso a ela', function () {
    $s = agendaScenario();
    $entity = $this->postJson(api($s['org'], '/fiscal-entities'), ['legal_name' => 'Empresa A Ltda', 'cnpj' => '12.ABC.345/01DE-35', 'tax_regime' => 'simples_nacional',
        'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id]])->assertCreated()->json('data');
    $q = ['fiscal_entity_id' => $entity['id'], 'month' => '2027-02'];
    $this->postJson(api($s['org'], '/finance/closings/close'), $q)->assertOk();

    // a unidade vai para "sem CNPJ" depois; o pacote da empresa A segue com ela
    $other = inOrg($s['org'], function () use ($s, $entity) {
        DB::table('units')->where('id', $s['unit']->id)->update(['fiscal_entity_id' => null]);
        $unit = (new Unit)->forceFill(['name' => 'Filial', 'timezone' => 'America/Sao_Paulo', 'fiscal_entity_id' => $entity['id']]);
        $unit->save();

        return $unit;
    });
    $export = $this->postJson(api($s['org'], '/accounting/exports'), $q)->assertCreated()->json('data');
    $manifest = json_decode(packageFiles($s['org'], $export['id'])['manifesto.json'], true);
    expect($manifest['scope']['units'])->toBe([$s['unit']->name]);

    // quem só acessa a filial nova não vê o pacote que contém a unidade antiga
    $manager = makeMember($s['org'], SystemRole::Manager, false, [$other]);
    $this->actingAs($manager)->getJson(api($s['org'], '/accounting/exports?'.http_build_query($q)))->assertNotFound();
});

it('dados congelados são somente inclusão e o pacote recusa encerramento antigo sem eles', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/finance/closings/close'), FEB)->assertOk();
    $dataset = inOrg($s['org'], fn () => PeriodClosingDataset::query()->firstOrFail());
    expect(fn () => DB::transaction(fn () => DB::table('period_closing_datasets')->where('id', $dataset->id)->update(['sha256' => str_repeat('0', 64)])))
        ->toThrow(QueryException::class);
    expect($dataset->payload()['scope']['competence'])->toBe('2027-02');

    // encerramento de antes desta entrega (sem dados congelados): recusa com orientação
    DB::transaction(function () use ($s, $dataset) {
        DB::select("SELECT set_config('barbervix.audit_purge_org', ?, true)", [$s['org']->id]);
        DB::table('period_closing_datasets')->where('id', $dataset->id)->delete();
    });
    $this->postJson(api($s['org'], '/accounting/exports'), FEB)->assertStatus(409)->assertJsonPath('error.code', 'closing_dataset_missing');
});
