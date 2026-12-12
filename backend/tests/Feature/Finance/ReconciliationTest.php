<?php

use App\Domain\Access\SystemRole;
use App\Domain\Reconciliation\StatementParser;
use App\Support\PrivateStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Conciliação (1.28). Relógio: 01/03/2027 08:00 em São Paulo. */
function ofx(string $acct, array $trns): string
{
    $body = implode("\n", array_map(fn ($t) => "<STMTTRN>\n<TRNTYPE>OTHER\n<DTPOSTED>{$t[0]}120000[-3:BRT]\n<TRNAMT>{$t[1]}\n<FITID>{$t[2]}\n<MEMO>{$t[3]}\n</STMTTRN>", $trns));

    return "OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nCHARSET:1252\n\n<OFX>\n<BANKMSGSRSV1><STMTTRNRS><STMTRS>\n<BANKACCTFROM>\n<BANKID>001\n<ACCTID>98765-{$acct}\n</BANKACCTFROM>\n<BANKTRANLIST>\n<DTSTART>20270301\n<DTEND>20270331\n{$body}\n</BANKTRANLIST>\n</STMTRS></STMTTRNRS></BANKMSGSRSV1>\n</OFX>\n";
}

function bankSetup(array $s): array
{
    $bank = test()->postJson(api($s['org'], '/finance/financial-accounts'), ['kind' => 'bank', 'name' => 'Banco da loja', 'unit_id' => $s['unit']->id, 'account_hint' => '1234'])->assertCreated()->json('data');
    $base = ['unit_id' => $s['unit']->id, 'financial_account_id' => $bank['id']];
    test()->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'capital_contribution', 'amount_cents' => 50000, 'occurred_on' => '2027-03-01', 'description' => 'Aporte'])->assertCreated();
    test()->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'expense', 'amount_cents' => 12000, 'occurred_on' => '2027-03-01', 'settled_on' => '2027-03-01', 'description' => 'Internet'])->assertCreated();
    test()->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'expense', 'amount_cents' => 8000, 'occurred_on' => '2027-03-01', 'settled_on' => '2027-03-01', 'description' => 'Luz'])->assertCreated();

    return $bank;
}

beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

it('importa OFX com prévia, deduplica, sugere e confere 1:1 e N:1 com tarifa justificada; desfaz com motivo', function () {
    $s = agendaScenario();
    $bank = bankSetup($s);
    $file = fn () => UploadedFile::fake()->createWithContent('extrato.ofx', ofx('1234', [
        ['20270301', '500.00', 'A1', 'TED RECEBIDA SOCIO'], ['20270302', '-120,00', 'A2', 'DEBITO INTERNET'],
        ['20270302', '-80.00', 'A3', 'CONTA LUZ'], ['20270301', '-3.50', 'A4', 'TARIFA PACOTE'],
    ]));
    $prev = $this->post(api($s['org'], '/finance/reconciliation/imports'), ['financial_account_id' => $bank['id'], 'file' => $file()], ['Accept' => 'application/json'])
        ->assertCreated()->json('data');
    expect($prev)->toMatchArray(['status' => 'preview', 'lines_count' => 4, 'duplicates_count' => 0, 'account_ref' => '••••1234', 'account_mismatch' => false, 'credits_label' => 'R$ 500,00']);
    $this->postJson(api($s['org'], "/finance/reconciliation/imports/{$prev['id']}/confirm"))->assertOk()->assertJsonPath('data.status', 'confirmed');

    // reimportar o mesmo arquivo: tudo duplicado
    $this->post(api($s['org'], '/finance/reconciliation/imports'), ['financial_account_id' => $bank['id'], 'file' => $file()], ['Accept' => 'application/json'])
        ->assertStatus(409)->assertJsonPath('error.code', 'statement_already_imported');

    $view = $this->getJson(api($s['org'], "/finance/reconciliation?financial_account_id={$bank['id']}&month=2027-03"))->assertOk()->json('data');
    $lines = collect($view['lines'])->keyBy('description');
    $aporte = $lines['TED RECEBIDA SOCIO'];
    expect($aporte['suggestions'])->toHaveCount(1)->and($aporte['suggestions'][0]['confidence'])->toBe('high')
        ->and($view['summary']['pending'])->toBe(4);

    // 1:1 pela sugestão
    $this->postJson(api($s['org'], '/finance/reconciliation/matches'), ['financial_account_id' => $bank['id'], 'line_ids' => [$aporte['id']], 'entry_ids' => [$aporte['suggestions'][0]['entry_id']]])->assertCreated();
    // 1:N: duas linhas do extrato contra os dois pagamentos
    $entries = collect($view['entries'])->whereIn('amount_cents', [-12000, -8000])->pluck('id')->all();
    $this->postJson(api($s['org'], '/finance/reconciliation/matches'), ['financial_account_id' => $bank['id'],
        'line_ids' => [$lines['DEBITO INTERNET']['id'], $lines['CONTA LUZ']['id']], 'entry_ids' => $entries])->assertCreated();
    // o mesmo lançamento não confere duas vezes
    $this->postJson(api($s['org'], '/finance/reconciliation/matches'), ['financial_account_id' => $bank['id'], 'line_ids' => [$lines['TARIFA PACOTE']['id']], 'entry_ids' => [$entries[0]]])
        ->assertStatus(409)->assertJsonPath('error.code', 'entry_not_available');
    // tarifa sem lançamento: só com justificativa
    $this->postJson(api($s['org'], '/finance/reconciliation/matches'), ['financial_account_id' => $bank['id'], 'line_ids' => [$lines['TARIFA PACOTE']['id']], 'entry_ids' => []])
        ->assertStatus(422)->assertJsonPath('error.code', 'match_unbalanced')->assertJsonPath('error.details.difference_cents', -350);
    $fee = $this->postJson(api($s['org'], '/finance/reconciliation/matches'), ['financial_account_id' => $bank['id'], 'line_ids' => [$lines['TARIFA PACOTE']['id']], 'entry_ids' => [],
        'adjustment' => ['description' => 'Tarifa de pacote do banco']])->assertCreated()->json('data');
    $dre = collect($this->getJson(api($s['org'], '/finance/dre?month=2027-03'))->json('data.lines'))->pluck('cents', 'key');
    expect($dre['financial'])->toBe(-350);

    $after = $this->getJson(api($s['org'], "/finance/reconciliation?financial_account_id={$bank['id']}&month=2027-03"))->json('data.summary');
    expect($after['pending'])->toBe(0)->and($after['matched'])->toBe(4);

    // desfazer: linha volta a pendente e o lançamento da tarifa é estornado
    $this->postJson(api($s['org'], "/finance/reconciliation/matches/{$fee['id']}/undo"), ['reason' => 'Tarifa já lançada em conta a pagar'])->assertOk();
    $dre = collect($this->getJson(api($s['org'], '/finance/dre?month=2027-03'))->json('data.lines'))->pluck('cents', 'key');
    expect($dre['financial'])->toBe(0);
    $this->postJson(api($s['org'], "/finance/reconciliation/lines/{$lines['TARIFA PACOTE']['id']}/ignore"), ['reason' => 'Será conferida no mês que vem'])->assertOk();
    $this->postJson(api($s['org'], "/finance/reconciliation/lines/{$lines['TARIFA PACOTE']['id']}/restore"))->assertOk();
});

it('CSV pede mapeamento com sugestão, aceita débito/crédito e avisa conta divergente', function () {
    $s = agendaScenario();
    $bank = bankSetup($s);
    $csv = "\u{FEFF}Data;Histórico;Débito;Crédito;Documento\n01/03/2027;APORTE;;500,00;1\n02/03/2027;INTERNET;120,00;;2\n;SALDO DO DIA;;;\n";
    $up = fn (array $extra = []) => $this->post(api($s['org'], '/finance/reconciliation/imports'), ['financial_account_id' => $bank['id'],
        'file' => UploadedFile::fake()->createWithContent('extrato.csv', $csv)] + $extra, ['Accept' => 'application/json']);
    $r = $up()->assertStatus(422)->assertJsonPath('error.code', 'mapping_required')->json('error.details');
    expect($r['guess'])->toMatchArray(['date' => 0, 'description' => 1, 'debit' => 2, 'credit' => 3, 'reference' => 4]);
    $prev = $up(['mapping' => ['date' => 0, 'description' => 1, 'debit' => 2, 'credit' => 3, 'date_format' => 'd/m/Y', 'has_header' => 1]])->assertCreated()->json('data');
    expect($prev['lines_count'])->toBe(2)->and($prev['debits_label'])->toBe('-R$ 120,00');
    $this->postJson(api($s['org'], "/finance/reconciliation/imports/{$prev['id']}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');

    $other = UploadedFile::fake()->createWithContent('x.ofx', ofx('0000', [['20270301', '500.00', 'Z1', 'X']]));
    $prev = $this->post(api($s['org'], '/finance/reconciliation/imports'), ['financial_account_id' => $bank['id'], 'file' => $other], ['Accept' => 'application/json'])->json('data');
    expect($prev['account_mismatch'])->toBeTrue();
    $this->postJson(api($s['org'], "/finance/reconciliation/imports/{$prev['id']}/confirm"))->assertStatus(422)->assertJsonPath('error.code', 'account_mismatch');
    $this->postJson(api($s['org'], "/finance/reconciliation/imports/{$prev['id']}/confirm"), ['confirm_account' => true])->assertOk();
});

it('leitor de valores e datas e isolamento de acesso', function () {
    expect(StatementParser::cents('1.234,56'))->toBe(123456)->and(StatementParser::cents('-12.3'))->toBe(-1230)
        ->and(StatementParser::cents('R$ 10,00 D'))->toBe(-1000)->and(StatementParser::cents('(5,00)'))->toBe(-500)->and(StatementParser::cents('abc'))->toBeNull();

    $s = agendaScenario();
    $bank = bankSetup($s);
    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], "/finance/reconciliation?financial_account_id={$bank['id']}"))->assertForbidden();
    $other = makeUnit($s['org'], 'Outra');
    $manager = makeMember($s['org'], SystemRole::Manager, false, [$other]);
    $this->actingAs($manager)->getJson(api($s['org'], "/finance/reconciliation?financial_account_id={$bank['id']}"))->assertNotFound();
    ['org' => $org2, 'owner' => $o2] = makeOrganization('Outra barbearia');
    makeUnit($org2);
    $this->actingAs($o2)->getJson(api($org2, "/finance/reconciliation?financial_account_id={$bank['id']}"))->assertNotFound();
});
