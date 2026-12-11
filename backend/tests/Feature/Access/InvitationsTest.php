<?php

use App\Domain\Access\SystemRole;
use App\Mail\MemberInvitationMail;
use App\Models\MemberInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    ['org' => $this->org, 'owner' => $this->owner] = makeOrganization('Barbearia Centro');
    $this->centro = makeUnit($this->org, 'Centro');
    $this->praia = makeUnit($this->org, 'Praia');
});

/** Convida e devolve o código do link que foi para o e-mail. */
function invite(object $test, string $email, array $extra = []): string
{
    $test->actingAs($test->owner)->postJson(api($test->org, '/invitations'), $extra + [
        'name' => 'Ana Barbeira', 'email' => $email,
        'role_id' => roleId($test->org, SystemRole::Professional),
        'all_units' => false, 'unit_ids' => [$test->centro->id],
    ])->assertCreated();

    return lastInviteToken();
}

function lastInviteToken(): string
{
    $token = null;
    Mail::assertQueued(MemberInvitationMail::class, function (MemberInvitationMail $mail) use (&$token) {
        $token = substr($mail->link, strrpos($mail->link, '/') + 1);

        return true;
    });

    return (string) $token;
}

it('convida sem criar vínculo nem conta, e o e-mail leva o link', function () {
    $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), [
        'name' => 'Ana', 'email' => 'ana@exemplo.com',
        'role_id' => roleId($this->org, SystemRole::Professional), 'all_units' => false, 'unit_ids' => [$this->centro->id],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.email', 'ana@exemplo.com')
        ->assertJsonPath('data.allowed_actions', ['resend', 'revoke'])
        ->assertJsonMissingPath('meta.temporary_password');

    expect(User::findByEmail('ana@exemplo.com'))->toBeNull();
    Mail::assertQueued(MemberInvitationMail::class, fn (MemberInvitationMail $m) => $m->hasTo('ana@exemplo.com')
        && str_contains($m->link, '/convite/') && $m->organizationName === 'Barbearia Centro');

    // Só o hash do código fica no banco; o e-mail fica cifrado.
    $row = DB::table('member_invitations')->first();
    expect($row->token_hash)->toBe(hash('sha256', lastInviteToken()))
        ->and($row->email)->not->toContain('ana@exemplo.com');
});

it('responde igual tendo ou não conta em outra barbearia (sem enumeração)', function () {
    makeOrganization('Outra', 'existente@exemplo.com');
    $payload = fn (string $email) => [
        'name' => 'Xavier', 'email' => $email, 'role_id' => roleId($this->org, SystemRole::Viewer), 'all_units' => true,
    ];

    $a = $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), $payload('existente@exemplo.com'))->assertCreated()->json();
    $b = $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), $payload('novo@exemplo.com'))->assertCreated()->json();

    $shape = fn (array $r) => array_keys($r['data']) + array_keys($r);
    expect($shape($a))->toBe($shape($b))->and($a)->not->toHaveKey('meta');
});

it('recusa convidar quem já é da equipe ou já tem convite pendente', function () {
    $pro = makeMember($this->org, SystemRole::Professional);
    $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), [
        'name' => 'Xavier', 'email' => $pro->email, 'role_id' => roleId($this->org, SystemRole::Viewer), 'all_units' => true,
    ])->assertStatus(409)->assertJsonPath('error.code', 'member_exists');

    invite($this, 'bia@exemplo.com');
    $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), [
        'name' => 'Bia', 'email' => 'BIA@exemplo.com ', 'role_id' => roleId($this->org, SystemRole::Viewer), 'all_units' => true,
    ])->assertStatus(409)->assertJsonPath('error.code', 'invite_pending');
});

it('quem não tem conta cria a senha pelo link e já entra na barbearia', function () {
    $token = invite($this, 'ana@exemplo.com');
    auth()->forgetGuards();

    $this->getJson("/api/v1/public/invitations/{$token}")->assertOk()
        ->assertJsonPath('data.organization.name', 'Barbearia Centro')
        ->assertJsonPath('data.role.name', 'Profissional')
        ->assertJsonPath('data.email_masked', 'an***@exemplo.com')
        ->assertJsonPath('data.account_exists', false)
        ->assertJsonPath('data.status', 'pending');

    $this->withHeaders(SPA)->postJson("/api/v1/public/invitations/{$token}/register", [
        'name' => 'Ana Souza', 'password' => 'curta', 'password_confirmation' => 'curta',
    ])->assertStatus(422);

    $this->withHeaders(SPA)->postJson("/api/v1/public/invitations/{$token}/register", [
        'name' => 'Ana Souza', 'password' => 'SenhaForte123', 'password_confirmation' => 'SenhaForte123',
    ])->assertCreated()->assertJsonPath('data.organization_id', $this->org->id);

    $user = User::findByEmail('ana@exemplo.com');
    expect($user->name)->toBe('Ana Souza')->and($user->must_change_password)->toBeFalse()
        ->and($user->email_verified_at)->not->toBeNull();
    $membership = membershipOf($user, $this->org);
    expect($membership->all_units)->toBeFalse()->and($membership->units->pluck('id')->all())->toBe([$this->centro->id]);

    // Já entrou: /me mostra a barbearia.
    $this->withHeaders(SPA)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.organizations.0.id', $this->org->id);

    // O link não serve duas vezes.
    $this->getJson("/api/v1/public/invitations/{$token}")->assertJsonPath('data.status', 'accepted');
    $this->withHeaders(SPA)->postJson("/api/v1/public/invitations/{$token}/register", [
        'name' => 'Outra', 'password' => 'SenhaForte123', 'password_confirmation' => 'SenhaForte123',
    ])->assertStatus(409)->assertJsonPath('error.code', 'invite_closed');
});

it('quem já tem conta precisa entrar com ela para aceitar', function () {
    ['owner' => $other] = makeOrganization('Outra', 'existente@exemplo.com');
    $token = invite($this, 'existente@exemplo.com');
    auth()->forgetGuards();

    $this->getJson("/api/v1/public/invitations/{$token}")->assertJsonPath('data.account_exists', true);
    $this->withHeaders(SPA)->postJson("/api/v1/public/invitations/{$token}/register", [
        'name' => 'Xavier', 'password' => 'SenhaForte123', 'password_confirmation' => 'SenhaForte123',
    ])->assertStatus(409)->assertJsonPath('error.code', 'account_exists');

    // Conta errada não aceita.
    $intruder = makeMember($this->org, SystemRole::Viewer);
    $this->actingAs($intruder)->postJson("/api/v1/invitations/{$token}/accept")
        ->assertForbidden()->assertJsonPath('error.code', 'invite_other_account');

    $this->actingAs($other)->postJson("/api/v1/invitations/{$token}/accept")
        ->assertOk()->assertJsonPath('data.organization_id', $this->org->id);
    expect(membershipOf($other, $this->org)->role->key)->toBe('professional')
        ->and(password_verify('Senha12345', $other->fresh()->password))->toBeTrue();
});

it('lista o convite em /me e permite aceitar ou recusar por dentro do app', function () {
    ['owner' => $other] = makeOrganization('Outra', 'existente@exemplo.com');
    invite($this, 'existente@exemplo.com');

    $me = $this->actingAs($other)->getJson('/api/v1/me')->assertOk();
    $me->assertJsonCount(1, 'data.invitations')
        ->assertJsonPath('data.invitations.0.organization.name', 'Barbearia Centro')
        ->assertJsonPath('data.invitations.0.role.name', 'Profissional');
    $id = $me->json('data.invitations.0.id');

    // Outra pessoa não acha o convite pelo id.
    $intruder = makeMember($this->org, SystemRole::Viewer);
    $this->actingAs($intruder)->postJson("/api/v1/me/invitations/{$id}/accept")->assertNotFound()->assertJsonPath('error.code', 'invalid_invite');

    $this->actingAs($other)->postJson("/api/v1/me/invitations/{$id}/decline")->assertOk()->assertJsonPath('data.status', 'declined');
    $this->actingAs($other)->getJson('/api/v1/me')->assertJsonCount(0, 'data.invitations');
    $this->actingAs($other)->postJson("/api/v1/me/invitations/{$id}/accept")->assertStatus(409)->assertJsonPath('error.code', 'invite_closed');
});

it('recusa pelo link sem login', function () {
    $token = invite($this, 'ana@exemplo.com');
    auth()->forgetGuards();

    $this->postJson("/api/v1/public/invitations/{$token}/decline")->assertOk()->assertJsonPath('data.status', 'declined');
    expect(User::findByEmail('ana@exemplo.com'))->toBeNull();
});

it('convite vencido não é aceito e pode ser reenviado com novo código', function () {
    $old = invite($this, 'ana@exemplo.com');
    $this->travel(MemberInvitation::VALID_DAYS + 1)->days();

    $list = $this->actingAs($this->owner)->getJson(api($this->org, '/invitations'))->assertOk();
    $list->assertJsonPath('data.0.status', 'expired')->assertJsonPath('data.0.allowed_actions', ['resend']);

    auth()->forgetGuards();
    $this->withHeaders(SPA)->postJson("/api/v1/public/invitations/{$old}/register", [
        'name' => 'Ana', 'password' => 'SenhaForte123', 'password_confirmation' => 'SenhaForte123',
    ])->assertStatus(410)->assertJsonPath('error.code', 'invite_expired');

    Mail::fake();
    $this->actingAs($this->owner)->postJson(api($this->org, '/invitations/'.$list->json('data.0.id').'/resend'))
        ->assertOk()->assertJsonPath('data.status', 'pending');
    $new = lastInviteToken();
    expect($new)->not->toBe($old);

    auth()->forgetGuards();
    $this->getJson("/api/v1/public/invitations/{$old}")->assertNotFound()->assertJsonPath('error.code', 'invalid_invite');
    $this->getJson("/api/v1/public/invitations/{$new}")->assertOk()->assertJsonPath('data.status', 'pending');
});

it('cancelar invalida o link', function () {
    $token = invite($this, 'ana@exemplo.com');
    $id = $this->actingAs($this->owner)->getJson(api($this->org, '/invitations'))->json('data.0.id');

    $this->actingAs($this->owner)->postJson(api($this->org, "/invitations/{$id}/revoke"))->assertOk()->assertJsonPath('data.status', 'revoked');
    $this->actingAs($this->owner)->getJson(api($this->org, '/invitations'))->assertJsonCount(0, 'data');

    auth()->forgetGuards();
    $this->getJson("/api/v1/public/invitations/{$token}")->assertJsonPath('data.status', 'revoked');
    $this->postJson("/api/v1/public/invitations/{$token}/decline")->assertStatus(409)->assertJsonPath('error.code', 'invite_closed');
});

it('gerente não mexe em convite de perfil maior; caixa não vê convites', function () {
    $this->actingAs($this->owner)->postJson(api($this->org, '/invitations'), [
        'name' => 'Sócio', 'email' => 'socio@exemplo.com', 'role_id' => roleId($this->org, SystemRole::Owner), 'all_units' => true,
    ])->assertCreated();
    $id = $this->actingAs($this->owner)->getJson(api($this->org, '/invitations'))->json('data.0.id');

    $manager = makeMember($this->org, SystemRole::Manager);
    $this->actingAs($manager)->getJson(api($this->org, '/invitations'))->assertJsonPath('data.0.allowed_actions', []);
    $this->actingAs($manager)->postJson(api($this->org, "/invitations/{$id}/revoke"))->assertForbidden()->assertJsonPath('error.code', 'insufficient_role');

    $cashier = makeMember($this->org, SystemRole::Cashier);
    $this->actingAs($cashier)->getJson(api($this->org, '/invitations'))->assertForbidden();
});

it('convite de outra barbearia não é encontrado', function () {
    invite($this, 'ana@exemplo.com');
    $id = $this->actingAs($this->owner)->getJson(api($this->org, '/invitations'))->json('data.0.id');
    ['org' => $orgB, 'owner' => $ownerB] = makeOrganization('B');

    $this->actingAs($ownerB)->postJson(api($orgB, "/invitations/{$id}/revoke"))->assertNotFound();
});

it('código inválido devolve 404 genérico', function () {
    $this->getJson('/api/v1/public/invitations/'.str_repeat('a', 48))->assertNotFound()->assertJsonPath('error.code', 'invalid_invite');
    $this->getJson('/api/v1/public/invitations/curto')->assertNotFound()->assertJsonPath('error.code', 'invalid_invite');
});

it('auditoria do convite não guarda e-mail nem código', function () {
    $token = invite($this, 'ana@exemplo.com');
    auth()->forgetGuards();
    $this->withHeaders(SPA)->postJson("/api/v1/public/invitations/{$token}/register", [
        'name' => 'Ana', 'password' => 'SenhaForte123', 'password_confirmation' => 'SenhaForte123',
    ])->assertCreated();

    $raw = DB::table('audit_logs')->get()->toJson();
    $actions = DB::table('audit_logs')->pluck('action')->all();
    expect($raw)->not->toContain('ana@exemplo.com')->not->toContain($token)
        ->and($actions)->toContain('member.invited', 'member.invite_accepted', 'member.created', 'user.registered_by_invite');
});

it('apaga convites encerrados há mais de 30 dias', function () {
    invite($this, 'ana@exemplo.com');
    $id = $this->actingAs($this->owner)->getJson(api($this->org, '/invitations'))->json('data.0.id');
    $this->actingAs($this->owner)->postJson(api($this->org, "/invitations/{$id}/revoke"))->assertOk();
    invite($this, 'bia@exemplo.com');

    $this->artisan('barbervix:prune-invitations')->assertSuccessful();
    expect(DB::table('member_invitations')->count())->toBe(2);

    $this->travel(31)->days();
    $this->artisan('barbervix:prune-invitations')->assertSuccessful();
    // O revogado sai; o pendente venceu há 24 dias e ainda fica.
    expect(DB::table('member_invitations')->count())->toBe(1);
});
