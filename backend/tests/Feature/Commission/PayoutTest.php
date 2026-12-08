<?php

use App\Domain\Access\SystemRole;
use App\Models\AuditLog;
use App\Models\CommissionEntry;
use App\Models\CommissionPayout;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Entrega 1.14: acerto da comissão, recibo assinado e "Meus ganhos". */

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

function payoutData(array $s, array $extra = []): array
{
    return $extra + ['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'until' => '2027-03-01', 'method' => 'pix', 'paid_on' => '2027-03-01'];
}

/** PNG com um traço, como o quadro de assinatura envia. */
function signaturePng(bool $blank = false): string
{
    $img = imagecreatetruecolor(400, 150);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
    if (! $blank) {
        imagesetthickness($img, 4);
        imageline($img, 20, 120, 380, 30, imagecolorallocate($img, 20, 20, 20));
        imageline($img, 20, 30, 380, 120, imagecolorallocate($img, 20, 20, 20));
    }
    ob_start();
    imagepng($img);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
}

function joaoUser(array $s): User
{
    $user = makeMember($s['org'], SystemRole::Professional);
    test()->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$s['joao']}"), ['membership_id' => membershipOf($user, $s['org'])->id])->assertOk();

    return $user;
}

it('prévia só com liberados; emitir liga os lançamentos, soma vales e bônus e numera (R2–R6)', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $q = http_build_query(['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'until' => '2027-03-01']);
    $this->getJson(api($s['org'], "/commission-payouts/preview?{$q}"))->assertOk()
        ->assertJsonPath('data.count', 2)->assertJsonPath('data.commission_cents', 3200);
    $this->getJson(api($s['org'], "/commission-payouts/preview?{$q}&".http_build_query(['lines' => [['kind' => 'advance', 'amount_cents' => 1000], ['kind' => 'bonus', 'amount_cents' => 500]]])))
        ->assertJsonPath('data.net_label', 'R$ 27,00')->assertJsonPath('data.can_issue', true);
    $this->getJson(api($s['org'], '/commission-payouts/preview?'.http_build_query(['unit_id' => $s['unit']->id, 'professional_id' => $s['joao'], 'until' => '2027-03-09'])))
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_until');

    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s, ['lines' => [['kind' => 'advance', 'description' => 'Vale dia 1', 'amount_cents' => 4000]]]))
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_total');
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s, ['expected_count' => 5]))->assertStatus(409)->assertJsonPath('error.code', 'entries_changed');

    $p = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s, ['expected_count' => 2, 'lines' => [
        ['kind' => 'advance', 'description' => 'Vale dia 1', 'amount_cents' => 1000],
        ['kind' => 'bonus', 'description' => 'Meta da semana', 'amount_cents' => 500],
    ]]))->assertCreated()->json('data');
    expect($p)->toMatchArray(['code' => 'R-000001', 'net_label' => 'R$ 27,00', 'status' => 'pending_signature', 'intact' => true])
        ->and($p['document']['totals'])->toMatchArray(['commission' => 'R$ 32,00', 'net' => 'R$ 27,00'])
        ->and($p['allowed_actions'])->toBe(['pdf', 'cancel']);
    expect(inOrg($s['org'], fn () => CommissionEntry::query()->where('payout_id', $p['id'])->count()))->toBe(2);

    $this->getJson(api($s['org'], "/commission-payouts/preview?{$q}"))->assertJsonPath('data.count', 0);
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->assertStatus(422)->assertJsonPath('error.code', 'nothing_to_pay');
    expect(inOrg($s['org'], fn () => AuditLog::query()->where('action', 'commission_payout.created')->firstOrFail()->new_values))
        ->toMatchArray(['number' => 'R-000001', 'net' => 'R$ 27,00', 'method' => 'Pix']);
});

it('o profissional assina o próprio recibo com senha e desenho; assinado não muda (R9–R11)', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $id = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->assertCreated()->json('data.id');
    $joao = joaoUser($s);
    $sign = fn (array $body) => $this->postJson(api($s['org'], "/commission-payouts/{$id}/sign"), $body + ['accepted' => true]);

    // gerência não assina pelo profissional
    $sign(['password' => 'Senha12345', 'signature' => signaturePng()])->assertForbidden();

    $this->actingAs($joao);
    $this->getJson(api($s['org'], "/commission-payouts/{$id}"))->assertOk()->assertJsonPath('data.allowed_actions', ['pdf', 'sign', 'dispute']);
    $sign(['password' => 'errada', 'signature' => signaturePng()])->assertStatus(422)->assertJsonPath('error.code', 'invalid_password');
    $sign(['password' => 'Senha12345', 'signature' => signaturePng(blank: true)])->assertStatus(422)->assertJsonPath('error.code', 'signature_required');
    $sign(['password' => 'Senha12345', 'signature' => 'data:image/png;base64,AAAA'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_signature_image');
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/sign"), ['password' => 'Senha12345', 'signature' => signaturePng()])->assertStatus(422); // sem aceite

    $signed = $sign(['password' => 'Senha12345', 'signature' => signaturePng()])->assertOk()->json('data');
    expect($signed['status'])->toBe('signed')->and($signed['verification_code'])->toMatch('/^[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}$/')
        ->and($signed['signer_name'])->toBe($joao->name)->and($signed)->not->toHaveKey('signer_ip');
    $sign(['password' => 'Senha12345', 'signature' => signaturePng()])->assertStatus(409)->assertJsonPath('error.code', 'invalid_status');

    $row = inOrg($s['org'], fn () => CommissionPayout::query()->findOrFail($id));
    expect($row->signer_ip)->toBe('127.0.0.1')->and($row->evidence_hash)->toHaveLength(64);
    $log = inOrg($s['org'], fn () => AuditLog::query()->where('action', 'commission_payout.signed')->firstOrFail());
    expect(json_encode([$log->old_values, $log->new_values]))->not->toContain('127.0.0.1')->not->toContain('base64');

    $this->actingAs($s['owner']);
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/cancel"), ['reason' => 'erro'])->assertStatus(409)->assertJsonPath('error.code', 'payout_signed');
    expect(fn () => DB::table('commission_payouts')->where('id', $id)->update(['net_cents' => 1]))->toThrow(Exception::class);
});

it('senha errada 5 vezes bloqueia por 15 minutos', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $id = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->json('data.id');
    $this->actingAs(joaoUser($s));
    foreach (range(1, 5) as $_) {
        $this->postJson(api($s['org'], "/commission-payouts/{$id}/sign"), ['password' => 'x', 'signature' => signaturePng(), 'accepted' => true])->assertStatus(422);
    }
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/sign"), ['password' => 'Senha12345', 'signature' => signaturePng(), 'accepted' => true])
        ->assertStatus(429)->assertJsonPath('error.code', 'too_many_attempts');
});

it('contestar com motivo; a gerência cancela e os lançamentos voltam (R8, R12)', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $id = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->json('data.id');
    $joao = joaoUser($s);
    $this->actingAs($joao);
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/dispute"), ['reason' => 'ok'])->assertStatus(422);
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/dispute"), ['reason' => 'Faltou o corte de sábado'])->assertOk()
        ->assertJsonPath('data.status', 'disputed')->assertJsonPath('data.allowed_actions', ['pdf']);
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/cancel"), ['reason' => 'refazer'])->assertForbidden();

    $this->actingAs($s['owner']);
    $this->postJson(api($s['org'], "/commission-payouts/{$id}/cancel"), ['reason' => 'Refazer com o sábado'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(inOrg($s['org'], fn () => CommissionEntry::query()->whereNull('payout_id')->where('status', 'released')->count()))->toBe(2);
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->assertCreated()->assertJsonPath('data.code', 'R-000002');
});

it('PDF para gerência e para o profissional; 404 para outro profissional e recepção (R14–R16)', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $id = $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->json('data.id');
    $pdf = $this->get(api($s['org'], "/commission-payouts/{$id}/pdf"))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr((string) $pdf->getContent(), 0, 5))->toBe('%PDF-')
        ->and($pdf->headers->get('Content-Disposition'))->toContain('recibo-R-000001.pdf');

    $joao = joaoUser($s);
    $this->actingAs($joao)->get(api($s['org'], "/commission-payouts/{$id}/pdf"))->assertOk();

    $other = makeMember($s['org'], SystemRole::Professional);
    $this->actingAs($s['owner']);
    $pedro = professionalWith($s['org'], 'Pedro', [$s['unit']->id], [$s['corte']]);
    $this->actingAs($s['owner'])->patchJson(api($s['org'], "/professionals/{$pedro}"), ['membership_id' => membershipOf($other, $s['org'])->id])->assertOk();
    $this->actingAs($other)->get(api($s['org'], "/commission-payouts/{$id}/pdf"))->assertNotFound();
    $this->getJson(api($s['org'], '/commission-payouts'))->assertOk()->assertJsonCount(0, 'data');
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s))->assertForbidden();
    $this->actingAs(makeMember($s['org'], SystemRole::Cashier))->get(api($s['org'], "/commission-payouts/{$id}/pdf"))->assertNotFound();
});

it('meus ganhos mostra só o do profissional vinculado (R17)', function () {
    $s = agendaScenario();
    releasedCommission($s);
    $this->postJson(api($s['org'], '/commission-payouts'), payoutData($s, ['lines' => [['kind' => 'advance', 'description' => 'Vale', 'amount_cents' => 200]]]))->assertCreated();
    $joao = joaoUser($s);

    $data = $this->actingAs($joao)->getJson(api($s['org'], '/my-earnings?month=2027-03'))->assertOk()->json('data');
    $cards = collect($data['cards'])->pluck('value', 'label');
    expect($data['services'])->toBe(2)->and($cards['Produção'])->toBe('R$ 80,00')->and($cards['Comissão liberada'])->toBe('R$ 32,00')
        ->and($cards['Aguardando assinatura'])->toBe('R$ 30,00')->and($cards['Recebido'])->toBe('R$ 0,00')
        ->and($data['payouts'])->toHaveCount(1)->and($data['days'][0]['services'])->toBe(2);

    $this->actingAs($s['owner'])->getJson(api($s['org'], '/my-earnings'))->assertOk()->assertJsonPath('data', null);
    $nav = fn (User $u) => collect($this->actingAs($u)->withHeaders(SPA)->getJson('/api/v1/me')->json('data.organizations.0.navigation'))->pluck('key');
    expect($nav($joao))->toContain('earnings')->not->toContain('commissions')
        ->and($nav($s['owner']))->toContain('commissions')->not->toContain('earnings');
});
