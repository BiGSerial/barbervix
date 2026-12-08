<?php

use Carbon\CarbonImmutable;

it('lista horários dentro do expediente, fora da pausa e a partir de agora', function () {
    $s = agendaScenario();
    $data = slotsFor($s['org'], $s['unit']->id, [$s['corte']]);
    $slots = $data['professionals'][0]['slots'];

    expect($slots[0])->toBe('09:00')
        ->and($slots)->toContain('11:30')->not->toContain('11:45', '12:00', '12:30')
        ->and($slots)->toContain('13:00', '17:30')->not->toContain('17:45')
        ->and($data['estimated_total_label'])->toBe('R$ 45,00');

    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:05:00', 'America/Sao_Paulo'));
    expect(slotsFor($s['org'], $s['unit']->id, [$s['corte']])['professionals'][0]['slots'][0])->toBe('10:15');
});

it('soma a duração dos serviços e usa a duração própria do profissional', function () {
    $s = agendaScenario();
    $this->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['services' => [
        ['service_id' => $s['corte'], 'duration_min' => 40], ['service_id' => $s['barba'], 'duration_min' => null],
    ]])->assertOk();

    $p = slotsFor($s['org'], $s['unit']->id, [$s['corte'], $s['barba']])['professionals'][0];
    // 40 + 20 = 60 min de atendimento: o último início antes da pausa é 11:00.
    expect($p['duration_min'])->toBe(60)
        ->and($p['slots'])->toContain('11:00')->not->toContain('11:15');
});

it('respeita folga, bloqueio e feriado', function () {
    $s = agendaScenario();
    $this->postJson(api($s['org'], '/time-blocks'), ['kind' => 'block', 'unit_id' => $s['unit']->id, 'professional_id' => $s['joao'],
        'all_day' => false, 'starts_at' => '2027-03-01T14:00', 'ends_at' => '2027-03-01T15:00'])->assertCreated();
    $slots = slotsFor($s['org'], $s['unit']->id, [$s['corte']])['professionals'][0]['slots'];
    expect($slots)->toContain('13:30', '15:00')->not->toContain('13:45', '14:00', '14:30');

    $this->postJson(api($s['org'], '/time-blocks'), ['kind' => 'holiday', 'unit_id' => $s['unit']->id,
        'all_day' => true, 'start_date' => '2027-03-01', 'end_date' => '2027-03-01'])->assertCreated();
    $p = slotsFor($s['org'], $s['unit']->id, [$s['corte']])['professionals'][0];
    expect($p['slots'])->toBe([])->and($p['reason'])->toBe('full');
});

it('agendamento ocupa até o fim do intervalo de limpeza', function () {
    $s = agendaScenario();
    book($s['org'], $s, '10:00', [$s['barba']])->assertCreated(); // 10:00–10:20, livre de novo às 10:30

    $slots = slotsFor($s['org'], $s['unit']->id, [$s['corte']])['professionals'][0]['slots'];
    expect($slots)->toContain('09:30', '10:30')->not->toContain('09:45', '10:00', '10:15');
});

it('explica quando não há horário', function () {
    $s = agendaScenario();
    expect(slotsFor($s['org'], $s['unit']->id, [$s['corte']], null, '2027-03-02')['professionals'][0]['reason'])->toBe('no_schedule')
        ->and(slotsFor($s['org'], $s['unit']->id, [$s['corte']], null, '2027-02-28')['professionals'][0]['reason'])->toBe('past')
        ->and(slotsFor($s['org'], $s['unit']->id, [$s['corte']], null, '2027-12-01')['professionals'][0]['reason'])->toBe('too_far');
});

it('só oferece quem faz todos os serviços e serviço da unidade', function () {
    $s = agendaScenario();
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $pedro, $s['unit']->id, [['09:00', '18:00']]);

    $names = collect(slotsFor($s['org'], $s['unit']->id, [$s['corte'], $s['barba']])['professionals'])->pluck('name');
    expect($names->all())->toBe(['João S.']);

    $praia = makeUnit($s['org'], 'Praia');
    $this->getJson(api($s['org'], '/availability?'.http_build_query(['unit_id' => $praia->id, 'date' => '2027-03-01', 'service_ids' => [$s['corte']]])))
        ->assertStatus(422)->assertJsonPath('error.code', 'service_not_offered');
});
