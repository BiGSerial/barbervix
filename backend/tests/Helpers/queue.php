<?php

/** Ajudantes da fila (1.18 e 1.18b). */

/** Cenário da 1.18: João (09–18, pausa 12–13, corte e barba) e Pedro (09–18, só corte). */
function planScenario(): array
{
    $s = agendaScenario();
    $s['pedro'] = professionalWith($s['org'], 'Pedro A.', [$s['unit']->id], [$s['corte']]);
    workMonday($s['org'], $s['pedro'], $s['unit']->id, [['09:00', '18:00']]);

    return $s;
}

function board(array $s): array
{
    return test()->getJson(api($s['org'], '/queue?unit_id='.$s['unit']->id))->assertOk()->json('data');
}

function planOf(array $s, string $name): ?array
{
    return collect(board($s)['waiting'])->firstWhere('name', $name)['plan'] ?? null;
}

function act(array $s, string $visit, string $action): void
{
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => $action])->assertOk();
}
