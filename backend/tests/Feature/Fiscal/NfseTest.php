<?php

use App\Domain\Access\SystemRole;
use App\Domain\Fiscal\Nfse\DpsBuilder;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Models\AuditLog;
use App\Models\NfseDocument;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/** NFS-e Nacional 1.32a: rascunho da DPS validado no XSD oficial 1.02, sem assinatura nem transmissão. */
function nfseSetup(array $s): array
{
    $entity = test()->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '12.ABC.345/01DE-35', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();

    return [$entity, $tab];
}

function nfseProfile(array $s, string $entityId, array $over = []): void
{
    test()->putJson(api($s['org'], '/fiscal/nfse/profile'), $over + [
        'fiscal_entity_id' => $entityId, 'series' => '900', 'op_simp_nac' => '3', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0',
        'national_service_code' => '060101', 'service_description' => 'Serviços de barbearia', 'trib_issqn' => '1', 'ret_issqn' => '1',
        // valores de teste só no formato do XSD (competência 2027 exige o grupo); não são classificação recomendada
        'ibscbs_cst' => '000', 'ibscbs_class_trib' => '000001',
    ])->assertOk();
}

it('monta a DPS na ordem do XSD com identificador e valores no formato do esquema', function () {
    expect(DpsBuilder::money(8000))->toBe('80.00')->and(DpsBuilder::money(5))->toBe('0.05')->and(DpsBuilder::money(123456))->toBe('1234.56');
});

it('prepara rascunho de DPS de comanda paga, válido no XSD oficial, numerado e sem transmissão', function () {
    requireNfseSchemas($this);
    $s = agendaScenario();
    [$entity, $tab] = nfseSetup($s);
    $q = '?fiscal_entity_id='.$entity['id'].'&month=2027-03';

    // sem perfil: falta configuração
    $view = $this->getJson(api($s['org'], '/fiscal/nfse'.$q))->assertOk()->json('data');
    expect(collect($view['missing'])->pluck('code')->all())->toContain('series', 'op_simp_nac', 'national_service_code')
        ->and($view['transmission']['available'])->toBeFalse();
    $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertStatus(422)->assertJsonPath('error.code', 'fiscal_profile_incomplete');

    nfseProfile($s, $entity['id']);
    $view = $this->getJson(api($s['org'], '/fiscal/nfse'.$q))->assertOk()->json('data');
    expect($view['missing'])->toBe([])->and($view['candidates'][0])->toMatchArray(['tab_id' => $tab['id'], 'service_cents' => 8000, 'blocked' => null]);

    $doc = $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertCreated()->json('data');
    expect($doc['dps_id'])->toBe('DPS3205309212ABC34501DE35'.'00900'.'000000000000001')->and($doc['number'])->toBe(1);
    $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertStatus(409)->assertJsonPath('error.code', 'fiscal_document_duplicate');

    $xml = $this->get(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/xml"))->assertOk();
    expect($xml->headers->get('content-disposition'))->toContain('nao-transmitido');
    $content = $xml->getContent();
    expect(NfseSchema::validate($content))->toBe([])
        ->and($content)->toContain('<tpAmb>2</tpAmb>', '<cTribNac>060101</cTribNac>', '<vServ>80.00</vServ>', '<opSimpNac>3</opSimpNac>', '<dCompet>2027-03-01</dCompet>')
        ->not->toContain('<toma>', 'Signature');
    // XML cifrado em repouso
    $raw = inOrg($s['org'], fn () => DB::table('nfse_documents')->where('id', $doc['id'])->value('xml'));
    expect($raw)->not->toContain('DPS');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'nfse.dps_prepared')->count()))->toBe(1);

    // descartar libera a comanda, mas o número não volta
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/discard"), ['reason' => 'teste de descarte'])->assertOk();
    $again = $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertCreated()->json('data');
    expect($again['number'])->toBe(2);
});

it('identifica o tomador quando a comanda tem um, e o XML continua válido', function () {
    requireNfseSchemas($this);
    $s = agendaScenario();
    $entity = $this->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '11222333000181', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    $tab = payableTab($s);
    $company = $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'company', 'name' => 'Empresa Tomadora Ltda', 'tax_id' => '12ABC34501DE35'])->json('data.id');
    $this->putJson(api($s['org'], "/tabs/{$tab['id']}/fiscal-parties"), ['payer_counterparty_id' => null, 'tax_taker_counterparty_id' => $company])->assertOk();
    openCash($s);
    pay($s, $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data'), [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();
    nfseProfile($s, $entity['id'], ['op_simp_nac' => '2', 'reg_ap_trib_sn' => null]);

    $doc = $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertCreated()->json('data');
    $content = $this->get(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/xml"))->getContent();
    expect(NfseSchema::validate($content))->toBe([])->and($content)->toContain('<toma><CNPJ>12ABC34501DE35</CNPJ><xNome>Empresa Tomadora Ltda</xNome></toma>')
        ->not->toContain('regApTribSN')
        ->and(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'nfse.dps_prepared')->first()->new_values))->not->toHaveKey('tax_id');
});

it('rejeita XML adulterado, DTD e comandas não concluídas; respeita permissões', function () {
    requireNfseSchemas($this);
    expect(NfseSchema::validate('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><DPS>&e;</DPS>'))->toBe(['DTD não é permitido.'])
        ->and(NfseSchema::validate('<DPS xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02"><infDPS/></DPS>'))->not->toBe([]);

    $s = agendaScenario();
    $entity = $this->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '11222333000181', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    nfseProfile($s, $entity['id']);
    $tab = payableTab($s); // fechada (serviço concluído): o fato gerador é a prestação, não o pagamento
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $tab['version']])->assertOk();
    $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertStatus(409)->assertJsonPath('error.code', 'nfse_tab_not_finished');
    $this->putJson(api($s['org'], '/fiscal/nfse/profile'), ['fiscal_entity_id' => $entity['id'], 'series' => '99999', 'op_simp_nac' => '3', 'reg_esp_trib' => '0',
        'national_service_code' => '060101', 'trib_issqn' => '1', 'ret_issqn' => '1'])->assertStatus(422);

    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], '/fiscal/nfse?fiscal_entity_id='.$entity['id'].'&month=2027-03'))->assertForbidden();
    $accountant = makeMember($s['org'], SystemRole::Accountant);
    $this->actingAs($accountant)->getJson(api($s['org'], '/fiscal/nfse?fiscal_entity_id='.$entity['id'].'&month=2027-03'))->assertOk()->assertJsonPath('data.candidates', []);
    $this->actingAs($accountant)->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertForbidden();
    $manager = makeMember($s['org'], SystemRole::Manager);
    $this->actingAs($manager)->putJson(api($s['org'], '/fiscal/nfse/profile'), ['fiscal_entity_id' => $entity['id']])->assertForbidden();
    expect(inOrg($s['org'], fn () => NfseDocument::query()->count()))->toBe(0);
});

/** No CI (NFSE_SCHEMAS_REQUIRED=1) a falta do XSD reprova; localmente, pula com o aviso. */
function requireNfseSchemas(TestCase $test): void
{
    if (NfseSchema::installed()) {
        return;
    }
    if (getenv('NFSE_SCHEMAS_REQUIRED') === '1') {
        $test->fail('XSD oficial da NFS-e ausente no CI (php artisan barbervix:nfse-schemas).');
    }
    $test->markTestSkipped('XSD oficial não instalado (php artisan barbervix:nfse-schemas).');
}
