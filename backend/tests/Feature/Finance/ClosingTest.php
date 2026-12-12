<?php

use App\Support\PrivateStorage;
use App\Domain\Access\SystemRole;
use App\Domain\Closing\ClosingSnapshot;
use App\Models\LedgerEntry;
use App\Models\PeriodClosingVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Encerramento mensal (1.29). Relógio: 01/03/2027 08:00 em São Paulo; encerra fevereiro. */
beforeEach(fn () => Storage::fake(PrivateStorage::diskName()));

function closingPost(array $s, string $action, array $extra = [])
{
    return test()->postJson(api($s['org'], "/finance/closings/{$action}"), ['fiscal_entity_id' => 'none', 'month' => '2027-02'] + $extra);
}

it('bloqueia com pendência, encerra com versão e hash, trava o mês e reabre só com motivo', function () {
    $s = agendaScenario();
    $bank = $this->postJson(api($s['org'], '/finance/financial-accounts'), ['kind' => 'bank', 'name' => 'Banco', 'unit_id' => $s['unit']->id, 'account_hint' => '1234'])->json('data');
    $base = ['unit_id' => $s['unit']->id, 'financial_account_id' => $bank['id']];
    $aporte = $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'capital_contribution', 'amount_cents' => 50000, 'occurred_on' => '2027-02-10', 'description' => 'Aporte'])
        ->assertCreated()->json('data.ids.0');
    $ofx = "OFXHEADER:100\n<OFX><BANKACCTFROM><ACCTID>1234</BANKACCTFROM><BANKTRANLIST>\n<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20270215<TRNAMT>-9.90<FITID>F1<MEMO>TARIFA</STMTTRN>\n</BANKTRANLIST></OFX>";
    $imp = $this->post(api($s['org'], '/finance/reconciliation/imports'), ['financial_account_id' => $bank['id'], 'file' => UploadedFile::fake()->createWithContent('e.ofx', $ofx)], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $this->postJson(api($s['org'], "/finance/reconciliation/imports/{$imp}/confirm"))->assertOk();

    $list = $this->getJson(api($s['org'], '/finance/closings?month=2027-02'))->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['fiscal_entity_id' => 'none', 'status' => 'open']);
    $this->postJson(api($s['org'], '/finance/closings/close'), ['fiscal_entity_id' => 'none', 'month' => '2027-03'])->assertStatus(422)->assertJsonPath('error.code', 'period_not_finished');

    closingPost($s, 'review')->assertOk()->assertJsonPath('data.status', 'review');
    $blocked = closingPost($s, 'close')->assertStatus(422)->assertJsonPath('error.code', 'closing_blocked')->json('error.details.checklist');
    expect(collect($blocked)->where('level', 'block')->pluck('code')->all())->toBe(['reconciliation_pending']);

    $line = $this->getJson(api($s['org'], "/finance/reconciliation?financial_account_id={$bank['id']}&month=2027-02"))->json('data.lines.0.id');
    $this->postJson(api($s['org'], "/finance/reconciliation/lines/{$line}/ignore"), ['reason' => 'Tarifa lançada em março'])->assertOk();
    closingPost($s, 'close', ['note' => 'Fevereiro conferido'])->assertOk()->assertJsonPath('data.version', 1);

    // mês travado: nada novo datado em fevereiro; março segue aberto
    $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'capital_contribution', 'amount_cents' => 100, 'occurred_on' => '2027-02-20', 'description' => 'Atrasado'])
        ->assertStatus(409)->assertJsonPath('error.code', 'period_closed');
    $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'capital_contribution', 'amount_cents' => 100, 'occurred_on' => '2027-03-01', 'description' => 'Março'])->assertCreated();
    // estorno de lançamento de mês encerrado cai no mês atual
    $this->postJson(api($s['org'], "/finance/ledger/{$aporte}/reverse"), ['reason' => 'Aporte em duplicidade'])->assertOk();
    $rev = inOrg($s['org'], fn () => LedgerEntry::query()->where('reversal_of', $aporte)->first());
    expect($rev->settled_on->toDateString())->toBe('2027-03-01');

    $show = $this->getJson(api($s['org'], '/finance/closings/show?fiscal_entity_id=none&month=2027-02'))->assertOk()->json('data');
    expect($show['status'])->toBe('closed')->and($show['checklist_source'])->toBe('snapshot')->and($show['versions'])->toHaveCount(1)
        ->and($show['allowed_actions'])->toBe(['deliver', 'reopen'])->and($show['snapshot']['counts']['cash_cents'])->toBe(50000);

    // hash reproduzível e versão imutável
    $v1 = inOrg($s['org'], fn () => PeriodClosingVersion::query()->where('version', 1)->firstOrFail());
    expect(hash('sha256', ClosingSnapshot::canonical($v1->snapshot)))->toBe($v1->sha256);
    expect(fn () => DB::transaction(fn () => DB::table('period_closing_versions')->where('id', $v1->id)->update(['note' => 'x'])))->toThrow(Exception::class);

    closingPost($s, 'deliver')->assertOk()->assertJsonPath('data.status', 'delivered');
    closingPost($s, 'validate')->assertForbidden(); // o proprietário não valida o próprio mês
    $manager = makeMember($s['org'], SystemRole::Manager);
    $this->actingAs($manager)->postJson(api($s['org'], '/finance/closings/reopen'), ['fiscal_entity_id' => 'none', 'month' => '2027-02', 'note' => 'x x x'])->assertForbidden();
    $this->actingAs($s['owner']);
    closingPost($s, 'reopen')->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    closingPost($s, 'reopen', ['note' => 'Nota de fornecedor chegou atrasada'])->assertOk()->assertJsonPath('data.status', 'review');
    $this->postJson(api($s['org'], '/finance/ledger'), $base + ['nature' => 'capital_contribution', 'amount_cents' => 100, 'occurred_on' => '2027-02-20', 'description' => 'Atrasado'])->assertCreated();
    closingPost($s, 'close')->assertOk()->assertJsonPath('data.version', 2);

    $show = $this->getJson(api($s['org'], '/finance/closings/show?fiscal_entity_id=none&month=2027-02'))->json('data');
    expect(collect($show['versions'])->pluck('version')->all())->toBe([2, 1])
        ->and(collect($show['events'])->pluck('action')->all())->toBe(['close', 'reopen', 'deliver', 'close', 'review']);
    $json = $this->get(api($s['org'], "/finance/closings/versions/{$v1->id}"))->assertOk()->json();
    expect($json['sha256'])->toBe($v1->sha256);
});

it('isola o encerramento: só quem acessa todas as unidades da empresa e tem a permissão', function () {
    $s = agendaScenario();
    makeUnit($s['org'], 'Outra');
    $partial = makeMember($s['org'], SystemRole::Manager, false, [$s['unit']]);
    $this->actingAs($partial)->getJson(api($s['org'], '/finance/closings?month=2027-02'))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($partial)->postJson(api($s['org'], '/finance/closings/review'), ['fiscal_entity_id' => 'none', 'month' => '2027-02'])->assertNotFound();
    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], '/finance/closings?month=2027-02'))->assertForbidden();
});
