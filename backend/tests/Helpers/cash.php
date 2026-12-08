<?php

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Comanda fechada de R$ 80,00 (Corte 45 + Barba 35) pronta para receber. */
function payableTab(array $s): array
{
    at('08:50');
    $appointment = book($s['org'], $s, '09:00', [$s['corte'], $s['barba']])->assertCreated()->json('data.id');
    test()->postJson(api($s['org'], "/appointments/{$appointment}/check-in"))->assertCreated();
    at('09:00');
    $visit = callNext($s['org'], $s['unit']->id, $s['joao'])->assertOk()->json('data.id');
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'start'])->assertOk();
    test()->postJson(api($s['org'], "/visits/{$visit}/transition"), ['action' => 'finish'])->assertOk();
    $tab = test()->getJson(api($s['org'], '/tabs'))->json('data.0.id');

    return test()->getJson(api($s['org'], "/tabs/{$tab}"))->assertJsonPath('data.status', 'closed')->json('data');
}

function methods(array $s): array
{
    return collect(test()->getJson(api($s['org'], "/units/{$s['unit']->id}/payment-methods"))->json('data'))->pluck('id', 'kind')->all();
}

function openCash(array $s, int $opening = 10000): string
{
    return test()->postJson(api($s['org'], '/cash/open'), ['unit_id' => $s['unit']->id, 'opening_cents' => $opening])->assertCreated()->json('data.id');
}

function pay(array $s, array $tab, array $parts, ?string $requestId = null): TestResponse
{
    return test()->postJson(api($s['org'], "/tabs/{$tab['id']}/pay"), ['version' => $tab['version'], 'request_id' => $requestId ?? (string) Str::uuid7(), 'parts' => $parts]);
}
