<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\CommissionEntry;
use App\Models\LedgerEntry;
use Illuminate\Testing\TestResponse;

/** Vínculos dos profissionais (1.24c). Relógio: 01/03/2027 08:00 em São Paulo. */
function contract(array $s, array $data): TestResponse
{
    return test()->postJson(api($s['org'], "/professionals/{$s['joao']}/contracts"), $data);
}

it('vínculo novo encerra o anterior na véspera, sem sobreposição e com histórico auditado', function () {
    $s = agendaScenario();
    $first = contract($s, ['kind' => 'employee', 'starts_on' => '2026-01-01', 'salary_cents' => 200000])->assertCreated()->json('data');
    expect($first)->toMatchArray(['kind_label' => 'Empregado (CLT)', 'active' => true, 'salary_label' => 'R$ 2.000,00']);

    contract($s, ['kind' => 'partner', 'starts_on' => '2027-02-01', 'union_registered_on' => '2027-01-20', 'reference' => 'Contrato 12/2027'])->assertCreated();
    $list = $this->getJson(api($s['org'], "/professionals/{$s['joao']}/contracts"))->assertOk()->json('data');
    expect($list)->toHaveCount(2)
        ->and($list[1]['ends_on'])->toBe('2027-01-31')
        ->and($list[0])->toMatchArray(['kind' => 'partner', 'share_label' => 'Cota-parte', 'regular' => true, 'salary_cents' => null]);

    // não começa antes de um vínculo existente nem é aceito como locatário sem aluguel
    contract($s, ['kind' => 'employee', 'starts_on' => '2027-02-01'])->assertStatus(409)->assertJsonPath('error.code', 'contract_overlap');
    contract($s, ['kind' => 'chair_renter', 'starts_on' => '2027-03-01'])->assertStatus(422)->assertJsonPath('error.code', 'chair_rent_required');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'contract.created')->count()))->toBe(2);

    // tipo e início não mudam; só dados do contrato
    $this->patchJson(api($s['org'], "/contracts/{$list[0]['id']}"), ['kind' => 'employee', 'notes' => 'Revisado'])->assertOk()
        ->assertJsonPath('data.kind', 'partner')->assertJsonPath('data.notes', 'Revisado');
    $this->postJson(api($s['org'], "/contracts/{$list[0]['id']}/end"), ['ends_on' => '2027-03-31', 'reason' => 'Fim da parceria'])->assertOk()->assertJsonPath('data.ends_on', '2027-03-31');
});

it('cota-parte de parceiro regular vira dedução; sem homologação segue como comissão e aparece como pendência', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/commission-rules'), ['type' => 'percent', 'percent_bp' => 5000, 'valid_from' => '2027-03-01'])->assertCreated();
    contract($s, ['kind' => 'partner', 'starts_on' => '2027-01-01', 'union_registered_on' => '2027-01-02'])->assertCreated();
    $tab = payableTab($s);
    openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => 8000]])->assertOk();

    $natures = inOrg($s['org'], fn () => LedgerEntry::query()->pluck('nature')->all());
    expect($natures)->toContain('partner_share')->not->toContain('commission')
        ->and(inOrg($s['org'], fn () => CommissionEntry::query()->pluck('contract_kind')->unique()->all()))->toBe(['partner']);

    $over = $this->getJson(api($s['org'], '/contracts'))->assertOk()->json();
    expect($over['meta']['pending_count'])->toBe(0);
});

it('sem homologação a parceria fica pendente; só quem tem permissão vê contratos', function () {
    $s = agendaScenario();
    contract($s, ['kind' => 'partner', 'starts_on' => '2027-01-01'])->assertCreated()->assertJsonPath('data.regular', false);
    expect($this->getJson(api($s['org'], '/contracts'))->json('meta.pending_count'))->toBe(1);

    $cashier = makeMember($s['org'], SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($s['org'], '/contracts'))->assertForbidden();
    $this->actingAs($cashier)->getJson(api($s['org'], "/professionals/{$s['joao']}/contracts"))->assertForbidden();
});
