<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\Counterparty;
use App\Support\Fiscal\TaxId;
use Illuminate\Support\Facades\DB;

/** Cadastro fiscal e contrapartes (1.24a, docs/etapa-1/contabil.md §1). */
it('valida CPF e CNPJ, inclusive o alfanumérico, sem confundir os tipos', function () {
    expect(TaxId::isValidCpf('52998224725'))->toBeTrue()
        ->and(TaxId::isValidCpf('52998224724'))->toBeFalse()
        ->and(TaxId::isValidCpf('11111111111'))->toBeFalse()
        ->and(TaxId::isValidCnpj('11222333000181'))->toBeTrue()
        ->and(TaxId::isValidCnpj(TaxId::normalize('12.ABC.345/01DE-35')))->toBeTrue() // exemplo oficial da Receita
        ->and(TaxId::isValidCnpj('12ABC34501DE36'))->toBeFalse()
        ->and(TaxId::isValidCnpj('12ABC34501DEX5'))->toBeFalse() // DV é sempre numérico
        ->and(TaxId::detect('12ABC34501DE35'))->toBe('cnpj')
        ->and(TaxId::mask('cpf', '52998224725'))->toBe('***.982.247-**');
});

it('reaproveita clientes e profissionais: cada um tem a contraparte ligada, só com o nome', function () {
    $s = agendaScenario();
    $list = $this->getJson(api($s['org'], '/counterparties?status=all'))->assertOk()->json();
    $names = collect($list['data'])->pluck('name')->all();
    expect($names)->toContain('Carlos Lima')
        ->and(collect($list['data'])->firstWhere('name', 'Carlos Lima'))->toMatchArray(['roles' => ['client'], 'tax_id_masked' => null, 'linked' => 'client'])
        ->and(collect($list['data'])->firstWhere('linked', 'professional'))->not->toBeNull();

    // o nome do cliente acompanha o cadastro
    $this->patchJson(api($s['org'], "/clients/{$s['client']}"), ['name' => 'Carlos A. Lima'])->assertOk();
    expect(inOrg($s['org'], fn () => Counterparty::query()->where('client_id', $s['client'])->value('name')))->toBe('Carlos A. Lima');
});

it('cifra o documento, barra duplicidade e mostra só a máscara; leitura integral exige permissão e vai ao histórico sem o valor', function () {
    $s = agendaScenario();
    $created = $this->postJson(api($s['org'], '/counterparties'), [
        'kind' => 'person', 'name' => 'Maria Pagadora', 'tax_id' => '529.982.247-25', 'roles' => ['payer'], 'city_ibge' => '3205309', 'state' => 'es',
    ])->assertCreated()->json('data');
    expect($created)->toMatchArray(['tax_id_masked' => '***.982.247-**', 'tax_id_type' => 'cpf', 'roles' => ['payer']])
        ->and($created['address']['state'])->toBe('ES')
        ->and($created['allowed_actions'])->toContain('edit', 'reveal_tax_id')
        ->and(json_encode($created))->not->toContain('52998224725');

    $raw = DB::table('counterparties')->where('id', $created['id'])->first();
    expect($raw->tax_id)->not->toContain('52998224725')->and($raw->tax_id_hash)->toHaveLength(64);

    // duplicidade, inclusive com outra pontuação
    $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'person', 'name' => 'Outra', 'tax_id' => '52998224725'])
        ->assertStatus(409)->assertJsonPath('error.code', 'duplicate_tax_identifier')->assertJsonPath('error.details.counterparty_id', $created['id']);
    // tipo errado e dígito inválido
    $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'company', 'name' => 'Empresa', 'tax_id' => '52998224725'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_tax_identifier');
    $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'company', 'name' => 'Fornecedor Alfa', 'tax_id' => '12.ABC.345/01DE-35', 'roles' => ['supplier']])
        ->assertCreated()->assertJsonPath('data.tax_id_masked', '12.***.***/01DE-**');

    // busca pelo documento exato, por igualdade no índice cego
    expect($this->getJson(api($s['org'], '/counterparties?q=52998224725'))->json('data.0.id'))->toBe($created['id']);

    $this->postJson(api($s['org'], "/counterparties/{$created['id']}/reveal"))->assertOk()->assertJsonPath('data.tax_id', '529.982.247-25');
    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'counterparty.tax_id_revealed')->first());
    expect($log)->not->toBeNull()->and(json_encode($log->new_values))->not->toContain('529');
    expect(json_encode(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'counterparty.created')->get()->toArray())))->not->toContain('52998224725');

    // recepção: vê e cadastra, mas não lê o documento completo
    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], "/counterparties/{$created['id']}"))->assertOk()->assertJsonPath('data.allowed_actions', ['edit']);
    $this->actingAs($cashier)->postJson(api($s['org'], "/counterparties/{$created['id']}/reveal"))->assertForbidden();
    $pro = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($pro)->getJson(api($s['org'], '/counterparties'))->assertForbidden();
});

it('o mesmo CPF em outra barbearia não colide nem aparece (isolamento por organização)', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'person', 'name' => 'Maria', 'tax_id' => '52998224725'])->assertCreated();
    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Outra Barbearia');
    $mine = $this->getJson(api($s['org'], '/counterparties?q=Maria'))->json('data.0.id');
    $this->actingAs($otherOwner)->postJson(api($other, '/counterparties'), ['kind' => 'person', 'name' => 'Maria', 'tax_id' => '52998224725'])->assertCreated();
    $this->actingAs($otherOwner)->getJson(api($other, "/counterparties/{$mine}"))->assertNotFound();
    $hashes = DB::table('counterparties')->whereNotNull('tax_id_hash')->pluck('tax_id_hash');
    expect($hashes->unique())->toHaveCount(2);
});

it('comanda distingue cliente atendido, pagador e tomador; identificação é opcional', function () {
    $s = agendaScenario();
    $tab = payableTab($s);
    expect($tab['fiscal_parties'])->toMatchArray(['payer' => null, 'tax_taker' => null, 'can_edit' => true]);
    $company = $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'company', 'name' => 'Empresa Tomadora Ltda', 'tax_id' => '11222333000181'])->json('data.id');
    $payer = $this->postJson(api($s['org'], '/counterparties'), ['kind' => 'person', 'name' => 'Pai do Cliente'])->json('data.id');

    $updated = $this->putJson(api($s['org'], "/tabs/{$tab['id']}/fiscal-parties"), ['payer_counterparty_id' => $payer, 'tax_taker_counterparty_id' => $company])->assertOk()->json('data');
    expect($updated['client']['name'])->toBe('Carlos Lima')
        ->and($updated['fiscal_parties']['payer']['name'])->toBe('Pai do Cliente')
        ->and($updated['fiscal_parties']['tax_taker'])->toMatchArray(['name' => 'Empresa Tomadora Ltda', 'tax_id_masked' => '11.***.***/0001-**', 'fiscal_address_complete' => false]);
    expect(inOrg($s['org'], fn () => Counterparty::query()->find($company)->roles))->toContain('tax_taker');

    // pagamento continua possível sem identificar ninguém
    $this->putJson(api($s['org'], "/tabs/{$tab['id']}/fiscal-parties"), ['payer_counterparty_id' => null, 'tax_taker_counterparty_id' => null])->assertOk();
    openCash($s);
    pay($s, $this->getJson(api($s['org'], "/tabs/{$tab['id']}"))->json('data'), [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();
});

it('empresa (CNPJ) do estabelecimento: CNPJ válido, único e ligado às unidades', function () {
    $s = agendaScenario();
    $entity = $this->postJson(api($s['org'], '/fiscal-entities'), [
        'legal_name' => 'Barbearia Teste Ltda', 'cnpj' => '12.ABC.345/01DE-35', 'tax_regime' => 'simples_nacional', 'city_ibge' => '3205309', 'unit_ids' => [$s['unit']->id],
    ])->assertCreated()->json('data');
    expect($entity)->toMatchArray(['cnpj_label' => '12.ABC.345/01DE-35', 'tax_regime_label' => 'Simples Nacional'])
        ->and($entity['units'][0]['id'])->toBe($s['unit']->id);
    $this->postJson(api($s['org'], '/fiscal-entities'), ['legal_name' => 'Outra Ltda', 'cnpj' => '12ABC34501DE35'])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_tax_identifier');
    $this->postJson(api($s['org'], '/fiscal-entities'), ['legal_name' => 'Outra Ltda', 'cnpj' => '12ABC34501DE36'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_tax_identifier');
    $manager = makeMember($s['org'], SystemRole::Manager);
    $this->actingAs($manager)->postJson(api($s['org'], '/fiscal-entities'), ['legal_name' => 'Outra Ltda', 'cnpj' => '11222333000181'])->assertForbidden();
});
