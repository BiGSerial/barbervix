<?php

use App\Actions\Fiscal\TransmitNfse;
use App\Domain\Access\SystemRole;
use App\Domain\Fiscal\Nfse\DanfseData;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Domain\Fiscal\Nfse\SafeXml;
use App\Domain\Fiscal\Nfse\XmlSigner;
use App\Domain\Fiscal\Providers\NationalNfseProvider;
use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\NfseAttempt;
use App\Models\NfseDocument;
use App\Models\NfseEvent;
use App\Models\NfseReceivedDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * NFS-e Nacional, transmissão (1.32b–d) com certificado de teste local e respostas simuladas por
 * Http::fake no formato dos contratos SEFIN/ADN. Nenhuma chamada sai da máquina; nada aqui é
 * homologação.
 */

const SEFIN = 'https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional';
const ADN = 'https://adn.producaorestrita.nfse.gov.br/contribuintes';

beforeEach(function () {
    Http::preventStrayRequests();
    config(['fiscal.certificate_key' => 'base64:'.base64_encode(random_bytes(32)), 'fiscal.nfse.transmission_enabled' => true]);
});

/** Empresa, perfil, certificado e DPS preparada de comanda fechada (não paga). */
function nfseReady($test): array
{
    requireNfseSchemas($test);
    $s = agendaScenario();
    $entity = $test->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '11222333000181', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    nfseProfile($s, $entity['id']);
    $c = nfseTestCertificate();
    $test->post(api($s['org'], '/fiscal/nfse/certificate'), [
        'fiscal_entity_id' => $entity['id'], 'mode' => 'own', 'password' => $c['password'],
        'file' => UploadedFile::fake()->createWithContent('empresa.pfx', $c['pfx']),
    ], ['Accept' => 'application/json'])->assertCreated();
    $tab = payableTab($s);
    $doc = $test->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertCreated()->json('data');

    return [$s, $entity, $tab, $doc];
}

function nfseOk(): Closure
{
    return function (Request $r) {
        $dps = SafeXml::fromGzipB64($r['dpsXmlGZipB64']);

        return Http::response(['tipoAmbiente' => 2, 'versaoAplicativo' => 'teste', 'dataHoraProcessamento' => '2027-03-01T10:00:00-03:00',
            'idDps' => 'x', 'chaveAcesso' => nfseTestKey('11222333000181'), 'nfseXmlGZipB64' => nfseGz(nfseTestAuthorized($dps, nfseTestKey('11222333000181'))), 'alertas' => []], 201);
    };
}

function nfseDoc(array $s, string $id): NfseDocument
{
    return inOrg($s['org'], fn () => NfseDocument::query()->findOrFail($id));
}

it('guarda o certificado cifrado com chave própria e recusa certificados fora do padrão', function () {
    requireNfseSchemas($this);
    $s = agendaScenario();
    $entity = $this->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '11222333000181', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    $send = fn (array $c, string $mode = 'own', ?string $password = null) => $this->post(api($s['org'], '/fiscal/nfse/certificate'), [
        'fiscal_entity_id' => $entity['id'], 'mode' => $mode, 'password' => $password ?? $c['password'],
        'file' => UploadedFile::fake()->createWithContent('c.pfx', $c['pfx']),
    ], ['Accept' => 'application/json']);

    $send(nfseTestCertificate(), 'own', 'errada')->assertStatus(422)->assertJsonPath('error.code', 'fiscal_certificate_invalid');
    $send(nfseTestCertificate('11222333000181', ['ca' => true]))->assertStatus(422)->assertJsonPath('error.code', 'fiscal_certificate_invalid');
    $send(nfseTestCertificate('11222333000181', ['oid' => false]))->assertStatus(422);
    $send(nfseTestCertificate('11222333000181', ['usage' => 'digitalSignature']))->assertStatus(422);
    // outra empresa: só como procuração
    $send(nfseTestCertificate('99888777000166'))->assertStatus(422)->assertJsonPath('error.code', 'fiscal_certificate_holder');
    $send(nfseTestCertificate('99888777000166'), 'delegated')->assertCreated();
    $send(nfseTestCertificate())->assertCreated();

    $rows = inOrg($s['org'], fn () => DB::table('fiscal_certificates')->orderBy('created_at')->get());
    expect($rows)->toHaveCount(2)->and($rows->pluck('status')->all())->toBe(['replaced', 'active'])
        ->and($rows[1]->password)->not->toContain('senha-teste')->and($rows[1]->pkcs12)->not->toBe(base64_encode(nfseTestCertificate()['pfx']));
    // a APP_KEY não abre o certificado
    expect(fn () => decrypt($rows[1]->pkcs12, false))->toThrow(Exception::class);
    $view = $this->getJson(api($s['org'], '/fiscal/nfse?fiscal_entity_id='.$entity['id'].'&month=2027-03'))->assertOk()->json('data.certificate');
    expect($view)->toMatchArray(['holder_type' => 'cnpj', 'mode' => 'own', 'usable' => true])->not->toHaveKeys(['pkcs12', 'password']);
    $audit = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'fiscal.certificate_uploaded')->latest('created_at')->first());
    expect(json_encode($audit->new_values))->not->toContain('senha-teste');

    // revogar descarta o conteúdo cifrado
    $this->postJson(api($s['org'], "/fiscal/nfse/certificate/{$view['id']}/revoke"), ['reason' => 'trocado'])->assertOk();
    expect(inOrg($s['org'], fn () => DB::table('fiscal_certificates')->where('id', $view['id'])->value('pkcs12')))->toBe('');

    // sem a chave própria configurada, não guarda
    config(['fiscal.certificate_key' => null]);
    $send(nfseTestCertificate())->assertStatus(500)->assertJsonPath('error.code', 'fiscal_certificate_key_missing');
});

it('assina, transmite e guarda a NFS-e autorizada; DANFSe e XML autorizado; comanda presa à nota', function () {
    [$s, $entity, $tab, $doc] = nfseReady($this);
    Http::fake([SEFIN.'/nfse' => nfseOk()]);

    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);
    $d = nfseDoc($s, $doc['id']);
    expect($d->status)->toBe('authorized')->and($d->access_key)->toBe(nfseTestKey('11222333000181'))->and($d->nfse_number)->toBe('1')
        ->and($d->attempts)->toBe(1);

    // o que saiu é exatamente a DPS assinada, válida no XSD e com assinatura conferível
    Http::assertSent(function (Request $r) use ($d) {
        $sent = SafeXml::fromGzipB64($r['dpsXmlGZipB64']);

        return $r->method() === 'POST' && $r->url() === SEFIN.'/nfse' && $sent === $d->signed_xml && NfseSchema::validate($sent) === []
            && XmlSigner::verify($sent, 'DPS')['valid'] === true;
    });
    expect(XmlSigner::verify($d->signed_xml)['valid'])->toBeTrue()->and($d->signed_xml)->toContain('xmldsig#rsa-sha1', 'REC-xml-c14n-20010315', 'URI="#'.$d->dps_id.'"')
        ->and(NfseSchema::validate($d->authorized_xml, 'NFSe_v1.02.xsd'))->toBe([]);
    // XML cifrado em repouso
    $raw = inOrg($s['org'], fn () => DB::table('nfse_documents')->where('id', $doc['id'])->first());
    expect($raw->authorized_xml)->not->toContain('NFSe')->and($raw->signed_xml)->not->toContain('Signature');

    $xml = $this->get(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/authorized-xml"))->assertOk();
    expect($xml->getContent())->toBe($d->authorized_xml);
    $pdf = $this->get(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/danfse"))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF');

    $data = DanfseData::fromXml($d->authorized_xml);
    expect($data)->toMatchArray(['homologation' => true, 'key' => nfseTestKey('11222333000181'), 'taker' => null, 'recipient_is_taker' => true])
        ->and($data['id'])->toMatchArray(['number' => '1', 'competence' => '01/03/2027', 'status' => 'NFS-e Gerada', 'emitter_type' => 'Prestador'])
        ->and($data['totals'])->toMatchArray(['service' => '80,00', 'net' => '80,00', 'net_with_ibscbs' => '-'])
        ->and($data['info'])->toContain('Lei nº 12.741/2012: Federais: - ; Estaduais: - ; Municipais: -')
        ->and($data['federal']['show_pis_cofins'])->toBeFalse();

    $view = $this->getJson(api($s['org'], '/fiscal/nfse?fiscal_entity_id='.$entity['id'].'&month=2027-03'))->json('data.documents.0');
    expect($view['allowed_actions'])->toContain('cancel', 'replace', 'danfse', 'authorized_xml')->not->toContain('transmit', 'discard');
    // nota viva prende a comanda
    $fresh = $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/reopen"), ['version' => $fresh['version']])->assertStatus(409)->assertJsonPath('error.code', 'tab_has_nfse');
    $this->postJson(api($s['org'], "/tabs/{$tab['id']}/cancel"), ['version' => $fresh['version'], 'reason' => 'teste'])->assertStatus(409);

    $attempt = inOrg($s['org'], fn () => NfseAttempt::query()->sole());
    expect($attempt->only(['operation', 'outcome', 'http_status']))->toBe(['operation' => 'submit', 'outcome' => 'ok', 'http_status' => 201]);
    expect(inOrg($s['org'], fn () => AuditLog::query()->whereIn('action', ['nfse.dps_queued', 'nfse.authorized'])->count()))->toBe(2);
});

it('recusa do governo libera a comanda e guarda o código, sem dados pessoais do complemento', function () {
    [$s, , $tab, $doc] = nfseReady($this);
    Http::fake([SEFIN.'/nfse' => Http::response(['tipoAmbiente' => 2, 'versaoAplicativo' => 't', 'dataHoraProcessamento' => '2027-03-01T10:00:00-03:00',
        'erros' => [['codigo' => 'E0014', 'descricao' => 'Conjunto de dados inválido', 'complemento' => 'CPF 12345678909']]], 400)]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);
    $d = nfseDoc($s, $doc['id']);
    expect($d->status)->toBe('rejected')->and($d->last_error_code)->toBe('E0014')->and($d->last_error_message)->toBe('Conjunto de dados inválido');
    expect(json_encode(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'nfse.rejected')->sole()->new_values)))->not->toContain('12345678909');
    // nova DPS (novo número) para a mesma comanda
    $again = $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertCreated()->json('data');
    expect($again['number'])->toBe(2);
});

it('sem resposta: fica "unknown", consulta pela DPS antes de qualquer reenvio e recupera a nota', function () {
    [$s, , , $doc] = nfseReady($this);
    $d = nfseDoc($s, $doc['id']);
    $key = nfseTestKey('11222333000181');
    $posts = 0;
    Http::fake([
        SEFIN.'/nfse' => function () use (&$posts) {
            $posts++;
            throw new ConnectionException('timeout');
        },
        SEFIN.'/dps/'.$d->dps_id => Http::response(['tipoAmbiente' => 2, 'versaoAplicativo' => 't', 'dataHoraProcessamento' => 'x', 'idDps' => $d->dps_id, 'chaveAcesso' => $key]),
    ]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);
    $d = nfseDoc($s, $doc['id']);
    expect($d->status)->toBe('unknown')->and($posts)->toBe(1)->and($d->last_error_code)->toBe('tempo_esgotado');

    // antes do intervalo de assentamento, nada é consultado
    inOrg($s['org'], fn () => app(TransmitNfse::class)->recover($d->id));
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/dps/'));

    $this->travel(3)->minutes();
    $authorized = nfseTestAuthorized($d->signed_xml, $key);
    Http::fake([SEFIN.'/nfse/'.$key => Http::response(['tipoAmbiente' => 2, 'versaoAplicativo' => 't', 'dataHoraProcessamento' => 'x', 'chaveAcesso' => $key, 'nfseXmlGZipB64' => nfseGz($authorized)])]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/refresh"))->assertOk()->assertJsonPath('data.status', 'authorized');
    expect($posts)->toBe(1); // não reenviou
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'nfse.authorized')->sole()->new_values['recovered']))->toBeTrue();
});

it('DPS não recebida pelo governo (404) volta para a fila com o mesmo Id', function () {
    [$s, , , $doc] = nfseReady($this);
    $d = nfseDoc($s, $doc['id']);
    $posts = 0;
    Http::fake([
        SEFIN.'/dps/*' => Http::response(['erros' => [['codigo' => 'E404', 'descricao' => 'DPS não encontrada']]], 404),
        SEFIN.'/nfse' => function (Request $r) use (&$posts) {
            $posts++;
            if ($posts === 1) {
                return Http::response('erro interno', 503);
            }

            return nfseOk()($r);
        },
    ]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);
    expect(nfseDoc($s, $doc['id'])->status)->toBe('unknown');
    $this->travel(3)->minutes();
    $this->artisan('barbervix:nfse-recover')->assertSuccessful();
    $d2 = nfseDoc($s, $doc['id']);
    expect($posts)->toBe(2)->and($d2->status)->toBe('authorized')->and($d2->dps_id)->toBe($d->dps_id)->and($d2->attempts)->toBe(2);
});

it('cancela por evento assinado e válido no XSD; recusa volta para autorizada', function () {
    [$s, , , $doc] = nfseReady($this);
    $key = nfseTestKey('11222333000181');
    Http::fake([SEFIN.'/nfse' => nfseOk(), SEFIN.'/nfse/'.$key.'/eventos' => Http::sequence()
        ->push(['tipoAmbiente' => 2, 'versaoAplicativo' => 't', 'dataHoraProcessamento' => 'x', 'erros' => [['codigo' => 'E0840', 'descricao' => 'Prazo de cancelamento expirado']]], 400)
        ->push(['tipoAmbiente' => 2, 'versaoAplicativo' => 't', 'dataHoraProcessamento' => 'x', 'eventoXmlGZipB64' => nfseGz('<evento xmlns="http://www.sped.fazenda.gov.br/nfse"/>')], 201)]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);

    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/cancel"), ['reason_code' => '1', 'reason' => 'curto'])->assertStatus(422);
    $r = $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/cancel"), ['reason_code' => '1', 'reason' => 'Erro na emissão: serviço lançado em duplicidade'])->assertOk()->json('data');
    expect($r)->toMatchArray(['status' => 'authorized', 'event_status' => 'rejected', 'error' => 'Prazo de cancelamento expirado']);

    $r = $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/cancel"), ['reason_code' => '1', 'reason' => 'Erro na emissão: serviço lançado em duplicidade'])->assertOk()->json('data');
    expect($r)->toMatchArray(['status' => 'cancelled', 'event_status' => 'registered']);
    $event = inOrg($s['org'], fn () => NfseEvent::query()->sole());
    expect(NfseSchema::validate($event->request_xml, NfseSchema::EVENT_ROOT))->toBe([])->and(XmlSigner::verify($event->request_xml)['valid'])->toBeTrue()
        ->and($event->request_id)->toBe('PRE'.$key.'101101')->and($event->request_xml)->toContain('<cMotivo>1</cMotivo>', '<CNPJAutor>11222333000181</CNPJAutor>');
    Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/eventos') && SafeXml::fromGzipB64($req['pedidoRegistroEventoXmlGZipB64']) === $event->request_xml);
    // nota cancelada libera a comanda; DANFSe sai com marca d'água
    expect(NfseDocument::LIVE)->not->toContain('cancelled');
    $this->get(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/danfse"))->assertOk();
});

it('substitui: nova DPS com grupo subst; ao autorizar, a original vira substituída', function () {
    [$s, , , $doc] = nfseReady($this);
    $key1 = nfseTestKey('11222333000181', 1);
    $key2 = nfseTestKey('11222333000181', 2);
    $n = 0;
    Http::fake([SEFIN.'/nfse' => function (Request $r) use (&$n, $key1, $key2) {
        $n++;
        $key = $n === 1 ? $key1 : $key2;
        $dps = SafeXml::fromGzipB64($r['dpsXmlGZipB64']);

        return Http::response(['tipoAmbiente' => 2, 'versaoAplicativo' => 't', 'dataHoraProcessamento' => 'x', 'chaveAcesso' => $key, 'nfseXmlGZipB64' => nfseGz(nfseTestAuthorized($dps, $key, $n))], 201);
    }]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);
    $sub = $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/replace"), ['reason_code' => '99', 'reason' => 'Correção do tomador da nota fiscal'])->assertCreated()->json('data');
    // só uma substituta por vez
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/replace"), ['reason_code' => '99'])->assertStatus(409);
    $subDoc = nfseDoc($s, $sub['id']);
    expect($subDoc->xml)->toContain('<subst><chSubstda>'.$key1.'</chSubstda><cMotivo>99</cMotivo>')->and(NfseSchema::validate($subDoc->xml))->toBe([]);

    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$sub['id']}/transmit"))->assertStatus(202);
    expect(nfseDoc($s, $sub['id'])->status)->toBe('authorized')->and(nfseDoc($s, $doc['id'])->status)->toBe('replaced');
    expect(DanfseData::fromXml(nfseDoc($s, $sub['id'])->authorized_xml)['info'])->toContain('NFS-e Subst.: '.$key1);
});

it('distribuição por NSU guarda documentos, avança o cursor e reflete cancelamento feito no portal', function () {
    [$s, $entity, , $doc] = nfseReady($this);
    $key = nfseTestKey('11222333000181');
    Http::fake([
        SEFIN.'/nfse' => nfseOk(),
        ADN.'/DFe/0*' => Http::response(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'TipoAmbiente' => 'HOMOLOGACAO', 'LoteDFe' => [
            ['NSU' => 2, 'ChaveAcesso' => $key, 'TipoDocumento' => 'EVENTO', 'TipoEvento' => 'CANCELAMENTO', 'ArquivoXml' => '<evento xmlns="http://www.sped.fazenda.gov.br/nfse"/>', 'DataHoraGeracao' => '2027-03-02T10:00:00'],
            ['NSU' => 1, 'ChaveAcesso' => $key, 'TipoDocumento' => 'NFSE', 'ArquivoXml' => nfseGz('<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"/>'), 'DataHoraGeracao' => '2027-03-01T10:00:00'],
        ]]),
        ADN.'/DFe/2*' => Http::response(['StatusProcessamento' => 'NENHUM_DOCUMENTO_LOCALIZADO', 'Erros' => [['Codigo' => 'E2220', 'Descricao' => 'Nenhum documento localizado']]], 404),
    ]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);

    $r = $this->postJson(api($s['org'], '/fiscal/nfse/distribution/sync'), ['fiscal_entity_id' => $entity['id']])->assertOk()->json('data');
    expect($r)->toMatchArray(['received' => 2, 'last_nsu' => 2, 'outcome' => 'ok']);
    expect(nfseDoc($s, $doc['id'])->status)->toBe('cancelled');
    $rows = inOrg($s['org'], fn () => NfseReceivedDocument::query()->orderBy('nsu')->get());
    expect($rows->pluck('document_type')->all())->toBe(['NFSE', 'EVENTO'])->and($rows[0]->xml)->toContain('<NFSe')->and($rows[0]->document_id)->toBe($doc['id']);
    // certificado da própria empresa: sem cnpjConsulta
    Http::assertSent(fn (Request $req) => str_contains($req->url(), '/DFe/0?lote=true') && ! str_contains($req->url(), 'cnpjConsulta'));

    // repetir não duplica
    $r = $this->postJson(api($s['org'], '/fiscal/nfse/distribution/sync'), ['fiscal_entity_id' => $entity['id']])->assertOk()->json('data');
    expect($r['received'])->toBe(0)->and(inOrg($s['org'], fn () => NfseReceivedDocument::query()->count()))->toBe(2);
});

it('transmissão desligada, produção sem a segunda chave e host fora da lista: nada sai', function () {
    [$s, , , $doc] = nfseReady($this);
    Http::fake();
    config(['fiscal.nfse.transmission_enabled' => false]);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(409)->assertJsonPath('error.code', 'nfse_transmission_disabled');
    config(['fiscal.nfse.transmission_enabled' => true, 'fiscal.nfse.endpoints.homologation.sefin' => 'https://example.com/SefinNacional']);
    $this->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertStatus(202);
    expect(nfseDoc($s, $doc['id']))->status->toBe('queued')->last_error_code->toBe('nfse_endpoint_not_allowed');
    expect(fn () => NationalNfseProvider::baseUrl('production', 'sefin'))->toThrow(BusinessRuleException::class);
    Http::assertNothingSent();
});

it('só quem tem nfse.transmit transmite, cancela ou envia certificado', function () {
    [$s, $entity, , $doc] = nfseReady($this);
    Http::fake();
    foreach ([SystemRole::Accountant, SystemRole::Cashier] as $role) {
        $u = makeMember($s['org'], $role);
        $this->actingAs($u)->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/transmit"))->assertForbidden();
        $this->actingAs($u)->postJson(api($s['org'], "/fiscal/nfse/documents/{$doc['id']}/cancel"), ['reason_code' => '1', 'reason' => 'Erro na emissão da nota'])->assertForbidden();
        $this->actingAs($u)->postJson(api($s['org'], '/fiscal/nfse/distribution/sync'), ['fiscal_entity_id' => $entity['id']])->assertForbidden();
    }
    Http::assertNothingSent();
});

it('competência a partir de 01/2027 exige IBS/CBS configurado; com ele, o grupo vai na DPS válida', function () {
    requireNfseSchemas($this);
    $s = agendaScenario();
    $entity = $this->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '11222333000181', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    nfseProfile($s, $entity['id'], ['ibscbs_cst' => null, 'ibscbs_class_trib' => null]);
    $tab = payableTab($s);
    $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertStatus(422)->assertJsonPath('error.code', 'nfse_ibscbs_required');
    $this->putJson(api($s['org'], '/fiscal/nfse/profile'), ['fiscal_entity_id' => $entity['id'], 'series' => '900', 'op_simp_nac' => '3', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0',
        'national_service_code' => '060101', 'trib_issqn' => '1', 'ret_issqn' => '1', 'ibscbs_cst' => '000'])->assertStatus(422); // CST sem cClassTrib
    nfseProfile($s, $entity['id'], ['ibscbs_ind_final' => '1']);
    $doc = $this->postJson(api($s['org'], '/fiscal/nfse/documents'), ['tab_id' => $tab['id']])->assertCreated()->json('data');
    $xml = nfseDoc($s, $doc['id'])->xml;
    expect($xml)->toContain('<IBSCBS><indFinal>1</indFinal><valores><trib><CST>000</CST><cClassTrib>000001</cClassTrib></trib></valores></IBSCBS>')
        ->and(NfseSchema::validate($xml))->toBe([]);
});

it('leitura defensiva: DTD, base64 inválido e bomba gzip são recusados', function () {
    expect(fn () => SafeXml::load('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'))->toThrow(RuntimeException::class, 'xml_dtd')
        ->and(fn () => SafeXml::fromGzipB64('não é base64!'))->toThrow(RuntimeException::class, 'payload_encoding')
        ->and(fn () => SafeXml::fromGzipB64(base64_encode('<x/>')))->toThrow(RuntimeException::class, 'payload_encoding');
    config(['fiscal.nfse.max_xml_bytes' => 1024 * 1024]);
    $bomb = base64_encode(gzencode(str_repeat('A', 20 * 1024 * 1024), 9));
    expect(fn () => SafeXml::fromGzipB64($bomb))->toThrow(RuntimeException::class);
});
