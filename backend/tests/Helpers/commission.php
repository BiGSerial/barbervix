<?php

use App\Domain\Access\SystemRole;
use App\Models\User;
use Illuminate\Support\Str;

/** Auxiliares de comissão, acerto e conta do profissional (1.14 e 1.15). */

/** Comanda de R$ 80,00 paga e caixa fechado com regra de 40%: R$ 32,00 liberados para o João. */
function releasedCommission(array $s): void
{
    test()->postJson(api($s['org'], '/commission-rules'), ['type' => 'percent', 'percent_bp' => 4000, 'valid_from' => '2027-03-01'])->assertCreated();
    $tab = payableTab($s);
    $session = openCash($s);
    pay($s, $tab, [['method_id' => methods($s)['pix'], 'amount_cents' => $tab['totals']['total_cents']]])->assertOk();
    $counts = collect(test()->getJson(api($s['org'], "/cash-sessions/{$session}"))->json('data.expected'))
        ->map(fn ($r) => ['method_id' => $r['method_id'], 'informed_cents' => $r['expected_cents']])->values()->all();
    test()->postJson(api($s['org'], "/cash-sessions/{$session}/close"), ['request_id' => (string) Str::uuid7(), 'counts' => $counts])->assertOk();
}

function adjust(array $s, string $kind, int $cents, string $description = 'Vale'): string
{
    return test()->postJson(api($s['org'], '/adjustments'), [
        'unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'kind' => $kind, 'amount_cents' => $cents,
        'method' => $kind === 'advance' ? 'cash' : null, 'description' => $description, 'occurred_on' => '2027-03-01',
    ])->assertCreated()->json('data.id');
}

function payoutData(array $s, array $extra = []): array
{
    return $extra + ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'until' => '2027-03-01', 'method' => 'pix', 'paid_on' => '2027-03-01'];
}

function joaoUser(array $s): User
{
    $user = makeMember($s['org'], SystemRole::Professional);
    test()->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();

    return $user;
}
