<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    ['org' => $this->org, 'owner' => $this->owner] = makeOrganization(ownerEmail: 'dono@exemplo.com');
});

it('faz login com credenciais válidas e expõe /me', function () {
    $this->withHeaders(SPA)
        ->postJson('/api/v1/auth/login', ['email' => 'DONO@exemplo.com ', 'password' => 'Senha12345'])
        ->assertOk()
        ->assertJsonPath('data.must_change_password', false);

    $this->withHeaders(SPA)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.user.email', 'dono@exemplo.com')
        ->assertJsonPath('data.organizations.0.id', $this->org->id)
        ->assertJsonPath('data.organizations.0.role.key', 'owner');
});

it('responde igual para senha errada e e-mail inexistente', function () {
    $wrong = $this->withHeaders(SPA)->postJson('/api/v1/auth/login', ['email' => 'dono@exemplo.com', 'password' => 'errada123']);
    $unknown = $this->withHeaders(SPA)->postJson('/api/v1/auth/login', ['email' => 'ninguem@exemplo.com', 'password' => 'errada123']);

    $wrong->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
    expect($unknown->status())->toBe(401)
        ->and($unknown->json('error'))->toBe($wrong->json('error'));
});

it('bloqueia login de usuário desativado com a mesma mensagem', function () {
    $this->owner->forceFill(['status' => User::STATUS_DISABLED])->save();

    $this->withHeaders(SPA)
        ->postJson('/api/v1/auth/login', ['email' => 'dono@exemplo.com', 'password' => 'Senha12345'])
        ->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
});

it('limita tentativas de login', function () {
    foreach (range(1, 5) as $_) {
        $this->withHeaders(SPA)->postJson('/api/v1/auth/login', ['email' => 'dono@exemplo.com', 'password' => 'x']);
    }

    $this->withHeaders(SPA)
        ->postJson('/api/v1/auth/login', ['email' => 'dono@exemplo.com', 'password' => 'Senha12345'])
        ->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
});

it('recusa login por sessão fora da origem da SPA', function () {
    $this->postJson('/api/v1/auth/login', ['email' => 'dono@exemplo.com', 'password' => 'Senha12345'])
        ->assertStatus(400)->assertJsonPath('error.code', 'stateful_origin_required');
});

it('guarda o e-mail cifrado e localiza pelo índice cego', function () {
    $raw = DB::table('users')->where('id', $this->owner->id)->first();

    expect($raw->email)->not->toContain('dono@exemplo.com')
        ->and($raw->email_hash)->toHaveLength(64)
        ->and(User::findByEmail(' Dono@Exemplo.com')?->id)->toBe($this->owner->id);
});

it('exige troca da senha provisória antes de operar', function () {
    $this->owner->forceFill(['must_change_password' => true])->save();
    $token = $this->owner->createToken('x');

    $this->actingAs($this->owner)->getJson(api($this->org, '/units'))
        ->assertStatus(403)->assertJsonPath('error.code', 'password_change_required');

    $this->actingAs($this->owner)->postJson('/api/v1/auth/password', [
        'current_password' => 'Senha12345',
        'password' => 'NovaSenha123',
        'password_confirmation' => 'NovaSenha123',
    ])->assertNoContent();

    expect($this->owner->fresh()->must_change_password)->toBeFalse()
        ->and($this->owner->tokens()->count())->toBe(0);
    $this->actingAs($this->owner->fresh())->getJson(api($this->org, '/units'))->assertOk();
});

it('valida a senha atual e a força da nova senha', function () {
    $this->actingAs($this->owner)->postJson('/api/v1/auth/password', [
        'current_password' => 'errada', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
    ])->assertStatus(422)->assertJsonPath('error.code', 'invalid_current_password');

    $this->actingAs($this->owner)->postJson('/api/v1/auth/password', [
        'current_password' => 'Senha12345', 'password' => 'curta', 'password_confirmation' => 'curta',
    ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['password']]]);
});

it('não autentica sem sessão', function () {
    $this->getJson('/api/v1/me')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
});
