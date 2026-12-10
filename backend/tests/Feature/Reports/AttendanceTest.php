<?php

use App\Domain\Access\SystemRole;
use App\Domain\Reports\AttendanceReport;

/** Relatório de atendimento (1.26). Relógio: 01/03/2027 08:00 em São Paulo. */
it('mede espera a partir do horário marcado, duração por serviço e % dentro da meta', function () {
    $s = agendaScenario();
    payableTab($s);

    $r = $this->getJson(api($s['org'], '/reports/attendance?from=2027-03-01&to=2027-03-01'))->assertOk()->json();
    expect($r['data']['totals']['visits'])->toBe(1)
        ->and($r['data']['totals']['done'])->toBe(1)
        ->and($r['data']['totals']['within_target'])->not->toBeNull()
        ->and($r['data']['professionals'])->not->toBeEmpty()
        ->and($r['meta']['can_set_target'])->toBeTrue();

    $this->putJson(api($s['org'], '/reports/attendance/target'), ['unit_id' => $s['unit']->id, 'minutes' => 0])->assertStatus(422);
    $this->putJson(api($s['org'], '/reports/attendance/target'), ['unit_id' => $s['unit']->id, 'minutes' => 10])->assertOk()->assertJsonPath('data.minutes', 10);
    $this->getJson(api($s['org'], '/reports/attendance?from=2027-01-01&to=2027-06-01'))->assertStatus(422)->assertJsonPath('error.code', 'invalid_period');

    $pro = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($pro)->getJson(api($s['org'], '/reports/attendance'))->assertForbidden();
});

it('estatísticas usam mediana e percentil 90', function () {
    expect(AttendanceReport::stats([1, 2, 3, 4, 100]))->toBe(['count' => 5, 'avg' => 22, 'median' => 3, 'p90' => 100])
        ->and(AttendanceReport::stats([]))->toBe(['count' => 0, 'avg' => null, 'median' => null, 'p90' => null]);
});
