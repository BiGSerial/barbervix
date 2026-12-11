<?php

use App\Domain\Access\SystemRole;
use App\Mail\ClosingAvailableMail;
use Illuminate\Support\Facades\Mail;

/** Portal do contador (1.30). Relógio: 01/03/2027 08:00 em São Paulo; mês encerrado: fevereiro. */
it('proprietário convida o contador; só o proprietário pode delegar a validação', function () {
    $s = agendaScenario();
    $payload = ['name' => 'Contabilidade Exemplo', 'email' => 'contador@exemplo.com', 'role_id' => roleId($s['org'], SystemRole::Accountant), 'all_units' => true, 'unit_ids' => []];
    $manager = makeMember($s['org'], SystemRole::Manager);
    $this->actingAs($manager)->postJson(api($s['org'], '/invitations'), $payload)->assertStatus(403)->assertJsonPath('error.code', 'role_escalation');
    $this->actingAs($s['owner'])->postJson(api($s['org'], '/invitations'), $payload)->assertCreated();
});

it('contador recebe aviso sem anexo, valida ou devolve, exporta e não opera nem altera', function () {
    Mail::fake();
    $s = agendaScenario();
    $accountant = makeMember($s['org'], SystemRole::Accountant);
    $mk = fn (string $a, array $x = []) => $this->postJson(api($s['org'], "/finance/closings/{$a}"), ['fiscal_entity_id' => 'none', 'month' => '2027-02'] + $x);

    $mk('close')->assertOk();
    $mk('deliver')->assertOk();
    Mail::assertQueued(ClosingAvailableMail::class, fn (ClosingAvailableMail $m) => $m->monthLabel === '02/2027' && $m->rawAttachments === [] && $m->attachments === []);
    Mail::assertQueuedCount(1);

    $this->actingAs($accountant);
    $over = $this->getJson(api($s['org'], '/accounting/overview'))->assertOk()->json();
    expect($over['meta']['awaiting'])->toBe(1)->and($over['data'][0]['status'])->toBe('delivered');
    $mk('return')->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    $mk('return', ['note' => 'Falta o comprovante do aluguel'])->assertOk()->assertJsonPath('data.status', 'closed');

    // contador não encerra, não disponibiliza, não reabre, não lança, não opera caixa
    $mk('deliver')->assertForbidden();
    $mk('reopen', ['note' => 'tentativa'])->assertForbidden();
    $this->postJson(api($s['org'], '/finance/ledger'), ['unit_id' => $s['unit']->id, 'nature' => 'capital_contribution', 'amount_cents' => 100, 'occurred_on' => '2027-03-01', 'description' => 'Aporte do contador'])->assertForbidden();
    $this->postJson(api($s['org'], '/cash/open'), ['unit_id' => $s['unit']->id, 'opening_cents' => 0])->assertForbidden();

    $this->actingAs($s['owner']);
    $mk('deliver')->assertOk();
    $this->actingAs($accountant);
    $mk('validate')->assertOk()->assertJsonPath('data.status', 'validated');
    $this->get(api($s['org'], '/finance/dre.csv?month=2027-02'))->assertOk();
    $show = $this->getJson(api($s['org'], '/finance/closings/show?fiscal_entity_id=none&month=2027-02'))->json('data');
    expect($show['allowed_actions'])->toBe([])
        ->and(collect($show['events'])->pluck('action')->all())->toBe(['validate', 'deliver', 'return', 'deliver', 'close']);
    $this->get(api($s['org'], "/finance/closings/versions/{$show['versions'][0]['id']}"))->assertOk();
});

it('contador limitado a unidades não vê empresa que não acessa por inteiro', function () {
    $s = agendaScenario();
    makeUnit($s['org'], 'Filial');
    $accountant = makeMember($s['org'], SystemRole::Accountant, false, [$s['unit']]);
    $this->actingAs($accountant)->getJson(api($s['org'], '/finance/closings?month=2027-02'))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($accountant)->getJson(api($s['org'], '/accounting/overview'))->assertOk()->assertJsonCount(0, 'data');
});
