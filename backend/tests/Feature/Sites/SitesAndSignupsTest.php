<?php

use App\Domain\Access\SystemRole;
use App\Mail\AccountExistsMail;
use App\Mail\AccountSignupMail;
use App\Mail\ClientLoginMail;
use App\Mail\ClientSignupMail;
use App\Mail\JoinRequestDecidedMail;
use App\Mail\JoinRequestReceivedMail;
use App\Mail\MailBrand;
use App\Mail\OwnerWelcomeMail;
use App\Mail\PasswordResetMail;
use App\Models\Client;
use App\Models\ClientSession;
use App\Models\EmailToken;
use App\Models\JoinRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Professional;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    ['org' => $this->org, 'owner' => $this->owner] = makeOrganization('Barbearia Centro');
    $this->centro = makeUnit($this->org, 'Centro');
});

/** Código do link do último e-mail daquele tipo. */
function linkToken(string $mailClass): string
{
    $token = null;
    Mail::assertQueued($mailClass, function ($mail) use (&$token) {
        $token = substr($mail->link, strrpos($mail->link, '/') + 1);

        return true;
    });

    return (string) $token;
}

it('A1–A3: profissional cria conta pela barbearia só depois de confirmar o e-mail, sem revelar quem já tem conta', function () {
    $this->withHeaders(SPA)->postJson('/api/v1/auth/signup', [
        'name' => 'Bruno  Navalha', 'email' => 'Bruno@Exemplo.com', 'password' => 'Navalha2026', 'site' => 'nao-existe', 'accept_terms' => true,
    ])->assertNotFound();
    $this->withHeaders(SPA)->postJson('/api/v1/auth/signup', [
        'name' => 'Bruno  Navalha', 'email' => 'Bruno@Exemplo.com', 'password' => 'Navalha2026', 'site' => 'barbearia-centro', 'accept_terms' => true,
    ])->assertStatus(202);
    expect(User::findByEmail('bruno@exemplo.com'))->toBeNull();
    $row = DB::table('email_tokens')->first();
    expect($row->payload)->not->toContain('bruno@exemplo.com')->and($row->payload)->not->toContain('Navalha2026');

    $token = linkToken(AccountSignupMail::class);
    $this->withHeaders(SPA)->postJson('/api/v1/auth/signup/confirm', ['token' => $token])->assertOk()->assertJsonPath('data.join_requested', true);
    $user = User::findByEmail('bruno@exemplo.com');
    expect($user)->not->toBeNull()->and($user->name)->toBe('Bruno Navalha')->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('Navalha2026', $user->password))->toBeTrue()
        ->and(DB::table('email_tokens')->value('payload'))->toBeNull();
    $this->assertAuthenticatedAs($user);
    // J1: confirmada a conta, o pedido para entrar na equipe já foi feito
    expect(JoinRequest::query()->where('user_id', $user->id)->where('organization_id', $this->org->id)->value('status'))->toBe(JoinRequest::PENDING);
    // uso único
    $this->withHeaders(SPA)->postJson('/api/v1/auth/signup/confirm', ['token' => $token])->assertStatus(410);

    // e-mail que já tem conta: mesma resposta; só o dono do e-mail fica sabendo
    auth()->guard('web')->logout();
    $this->withHeaders(SPA)->postJson('/api/v1/auth/signup', [
        'name' => 'Outro', 'email' => 'bruno@exemplo.com', 'password' => 'Outra12345x', 'site' => 'barbearia-centro', 'accept_terms' => true,
    ])->assertStatus(202);
    Mail::assertQueued(AccountExistsMail::class, fn ($m) => $m->hasTo('bruno@exemplo.com'));
    expect(EmailToken::query()->count())->toBe(1);
});

it('R1–R4: esqueci a senha com link de uso único e mesma resposta para qualquer e-mail', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ninguem@exemplo.com'])->assertStatus(202);
    Mail::assertNothingQueued();

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->owner->email])->assertStatus(202);
    $first = linkToken(PasswordResetMail::class);
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->owner->email])->assertStatus(202);
    // o pedido novo invalida o anterior
    $this->withHeaders(SPA)->postJson('/api/v1/auth/reset-password', ['token' => $first, 'password' => 'NovaSenha2026'])->assertStatus(410);

    $tokens = [];
    Mail::assertQueued(PasswordResetMail::class, function ($m) use (&$tokens) {
        $tokens[] = substr($m->link, strrpos($m->link, '/') + 1);

        return true;
    });
    $this->withHeaders(SPA)->postJson('/api/v1/auth/reset-password', ['token' => end($tokens), 'password' => 'curta'])->assertUnprocessable();
    $this->withHeaders(SPA)->postJson('/api/v1/auth/reset-password', ['token' => end($tokens), 'password' => 'NovaSenha2026'])->assertOk();
    expect(Hash::check('NovaSenha2026', $this->owner->fresh()->password))->toBeTrue();
    $this->withHeaders(SPA)->postJson('/api/v1/auth/reset-password', ['token' => end($tokens), 'password' => 'Outra2026xx'])->assertStatus(410);
});

it('W1–W4: página pública mostra só o que é público e respeita as chaves da barbearia', function () {
    inOrg($this->org, function () {
        Client::create(['name' => 'Cliente Secreto', 'phone' => '+5527999990000']);
    });
    $res = $this->getJson('/api/v1/public/sites/barbearia-centro')->assertOk()
        ->assertJsonPath('data.name', 'Barbearia Centro')
        ->assertJsonPath('data.client_signup', true)
        ->assertJsonPath('data.units.0.name', 'Centro');
    expect(json_encode($res->json()))->not->toContain('Cliente Secreto')->not->toContain('99999');

    $this->org->forceFill(['site_enabled' => false])->save();
    $this->getJson('/api/v1/public/sites/barbearia-centro')->assertNotFound();
    $this->getJson('/api/v1/public/sites/nao-existe')->assertNotFound();

    // a gerência liga e desliga pela marca
    $this->actingAs($this->owner)->patchJson(api($this->org, '/branding'), ['site_enabled' => true, 'site_show_prices' => false])->assertOk()
        ->assertJsonPath('data.site.enabled', true)->assertJsonPath('data.site.show_prices', false);
});

it('K1–K5: cliente se cadastra pela página, confirma o e-mail e entra na área dele', function () {
    $this->postJson('/api/v1/public/sites/barbearia-centro/clients', ['name' => 'Carla Souza', 'email' => 'carla@exemplo.com', 'phone' => '(27) 99888-7766'])
        ->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['consent']]]);
    $this->postJson('/api/v1/public/sites/barbearia-centro/clients', ['name' => 'Carla Souza', 'email' => 'carla@exemplo.com', 'phone' => '(27) 99888-7766', 'consent' => true])
        ->assertStatus(202);
    expect(inOrg($this->org, fn () => Client::query()->count()))->toBe(0);
    Mail::assertQueued(ClientSignupMail::class, fn ($m) => $m->hasTo('carla@exemplo.com') && $m->brand->name === 'Barbearia Centro' && ! $m->brand->platform);

    $res = $this->postJson('/api/v1/public/client/confirm', ['token' => linkToken(ClientSignupMail::class)])->assertOk()
        ->assertJsonPath('data.first_name', 'Carla')->assertJsonPath('data.existing', false)->assertCookie(ClientSession::COOKIE);
    $client = inOrg($this->org, fn () => Client::query()->first());
    expect($client->site_signup_at)->not->toBeNull()->and($client->contact_consent_at)->not->toBeNull()->and($client->phone)->toBe('+5527998887766');

    $cookie = $res->getCookie(ClientSession::COOKIE, false)->getValue();
    $this->withCredentials()->withUnencryptedCookie(ClientSession::COOKIE, $cookie)->getJson('/api/v1/client/me')->assertOk()
        ->assertJsonPath('data.client.first_name', 'Carla')->assertJsonPath('data.site.name', 'Barbearia Centro')
        ->assertJsonPath('data.upcoming', []);
    $this->withUnencryptedCookie(ClientSession::COOKIE, str_repeat('x', 48))->getJson('/api/v1/client/me')->assertUnauthorized();
});

it('K3: telefone digitado não dá acesso a cadastro de outro cliente', function () {
    inOrg($this->org, fn () => Client::create(['name' => 'Dono do Telefone', 'phone' => '+5527998887766', 'email' => 'dono@exemplo.com']));
    $this->postJson('/api/v1/public/sites/barbearia-centro/clients', ['name' => 'Intruso', 'email' => 'intruso@exemplo.com', 'phone' => '27998887766', 'consent' => true])->assertStatus(202);
    $this->postJson('/api/v1/public/client/confirm', ['token' => linkToken(ClientSignupMail::class)])->assertOk()->assertJsonPath('data.existing', false);
    $clients = inOrg($this->org, fn () => Client::query()->orderBy('name')->get());
    expect($clients)->toHaveCount(2)
        ->and($clients->firstWhere('name', 'Intruso')->phone)->toBeNull()
        ->and($clients->firstWhere('name', 'Dono do Telefone')->site_signup_at)->toBeNull();
});

it('M1–M7: entrada do cliente por link, correção dos dados e pedido de exclusão', function () {
    inOrg($this->org, fn () => Client::create(['name' => 'Davi Lima', 'email' => 'davi@exemplo.com']));
    $this->postJson('/api/v1/public/sites/barbearia-centro/client-login', ['email' => 'naoexiste@exemplo.com'])->assertStatus(202);
    Mail::assertNotQueued(ClientLoginMail::class);
    $this->postJson('/api/v1/public/sites/barbearia-centro/client-login', ['email' => 'DAVI@exemplo.com'])->assertStatus(202);
    $res = $this->postJson('/api/v1/public/client/session', ['token' => linkToken(ClientLoginMail::class)])->assertOk();
    $cookie = $res->getCookie(ClientSession::COOKIE, false)->getValue();

    $this->withCredentials()->withUnencryptedCookie(ClientSession::COOKIE, $cookie)->patchJson('/api/v1/client/me', ['name' => 'Davi Lima Souza', 'phone' => '27 99777-6655'])->assertOk()
        ->assertJsonPath('data.client.name', 'Davi Lima Souza')->assertJsonPath('data.client.phone', '(27) 99777-6655');
    $this->withCredentials()->withUnencryptedCookie(ClientSession::COOKIE, $cookie)->postJson('/api/v1/client/deletion')->assertOk();
    expect(inOrg($this->org, fn () => Client::query()->first()->deletion_requested_at))->not->toBeNull();
    $this->withCredentials()->withUnencryptedCookie(ClientSession::COOKIE, $cookie)->getJson('/api/v1/client/me')->assertUnauthorized();
});

it('J1–J6: profissional com conta própria pede para entrar; a gerência aceita e cria o perfil', function () {
    $pro = User::create(['name' => 'Rafa Tesoura', 'email' => 'rafa@exemplo.com', 'password' => 'Senha12345', 'status' => 'active']);
    $this->actingAs($pro)->postJson('/api/v1/me/join-requests', ['address' => 'https://nao-existe.barbervix.com.br'])->assertNotFound();
    $this->actingAs($pro)->postJson('/api/v1/me/join-requests', ['address' => 'barbearia-centro.barbervix.com.br', 'message' => 'Trabalho com degradê'])->assertCreated()
        ->assertJsonPath('data.join_requests.0.organization.name', 'Barbearia Centro');
    $this->actingAs($pro)->postJson('/api/v1/me/join-requests', ['address' => 'barbearia-centro'])->assertStatus(409);
    Mail::assertQueued(JoinRequestReceivedMail::class, fn ($m) => $m->hasTo($this->owner->email) && $m->professionalName === 'Rafa Tesoura');

    // sem vínculo, nada da barbearia
    expect($this->actingAs($pro)->getJson(api($this->org, '/clients'))->status())->toBeIn([403, 404]);

    $list = $this->actingAs($this->owner)->getJson(api($this->org, '/join-requests'))->assertOk()->assertJsonPath('data.0.name', 'Rafa Tesoura');
    $id = $list->json('data.0.id');
    $this->actingAs($this->owner)->postJson(api($this->org, "/join-requests/{$id}/accept"), [
        'role_id' => roleId($this->org, SystemRole::Professional), 'all_units' => false, 'unit_ids' => [$this->centro->id], 'professional_name' => 'Rafa',
    ])->assertOk();
    Mail::assertQueued(JoinRequestDecidedMail::class, fn ($m) => $m->hasTo('rafa@exemplo.com') && $m->accepted);

    $membership = inOrg($this->org, fn () => Membership::query()->where('user_id', $pro->id)->first());
    expect($membership)->not->toBeNull()
        ->and(inOrg($this->org, fn () => Professional::query()->where('membership_id', $membership->id)->value('display_name')))->toBe('Rafa');
    $this->actingAs($this->owner)->postJson(api($this->org, "/join-requests/{$id}/accept"), [
        'role_id' => roleId($this->org, SystemRole::Professional), 'all_units' => true,
    ])->assertStatus(409);

    // a mesma conta pode estar em outra barbearia
    ['org' => $other, 'owner' => $otherOwner] = makeOrganization('Navalha Norte');
    $this->actingAs($pro)->postJson('/api/v1/me/join-requests', ['address' => 'navalha-norte'])->assertCreated();
    $id2 = $this->actingAs($otherOwner)->getJson(api($other, '/join-requests'))->json('data.0.id');
    $this->actingAs($otherOwner)->postJson(api($other, "/join-requests/{$id2}/reject"))->assertOk();
    Mail::assertQueued(JoinRequestDecidedMail::class, fn ($m) => ! $m->accepted && $m->organizationName === 'Navalha Norte');
});

it('J4: só quem gerencia a equipe vê e decide os pedidos', function () {
    $reception = makeMember($this->org, SystemRole::Cashier);
    $this->actingAs($reception)->getJson(api($this->org, '/join-requests'))->assertForbidden();
});

it('P1–P2: só a BarberVix cria a barbearia; o dono cria a senha pelo link, no endereço da barbearia', function () {
    ['owner' => $admin] = makeOrganization('Vixforge Interna', 'admin@vixforge.test');
    Artisan::call('barbervix:platform-admin', ['email' => 'admin@vixforge.test']);
    $this->actingAs($admin)->postJson('/api/v1/platform/organizations', ['name' => 'Studio Lia', 'owner_name' => 'Lia Dona', 'owner_email' => 'lia@exemplo.com', 'subdomain' => 'studio-lia'])
        ->assertCreated()->assertJsonPath('data.owner_account', 'new');
    $mail = null;
    Mail::assertQueued(OwnerWelcomeMail::class, function ($m) use (&$mail) {
        $mail = $m;

        return $m->hasTo('lia@exemplo.com');
    });
    expect($mail->link)->toContain('/nova-senha/')->toContain('primeira=1');
    $token = (string) preg_replace('/\?.*$/', '', substr($mail->link, strrpos($mail->link, '/') + 1));
    app('auth')->forgetGuards();

    // reenviar invalida o link anterior
    $org = Organization::query()->where('subdomain', 'studio-lia')->firstOrFail();
    $this->actingAs($admin)->postJson("/api/v1/platform/organizations/{$org->id}/resend-welcome")->assertOk();
    app('auth')->forgetGuards();
    $this->withHeaders(SPA)->postJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'Navalha2026'])->assertStatus(410);
    $fresh = null;
    Mail::assertQueued(OwnerWelcomeMail::class, function ($m) use (&$fresh) {
        $fresh = (string) preg_replace('/\?.*$/', '', substr($m->link, strrpos($m->link, '/') + 1));

        return true;
    });
    $this->withHeaders(SPA)->postJson('/api/v1/auth/reset-password', ['token' => $fresh, 'password' => 'Navalha2026'])->assertOk()->assertJsonPath('data.signed_in', true);
    $lia = User::findByEmail('lia@exemplo.com');
    expect(Hash::check('Navalha2026', $lia->password))->toBeTrue()->and($lia->must_change_password)->toBeFalse()
        ->and(inOrg($org, fn () => membershipOf($lia, $org)->role->key))->toBe(SystemRole::Owner->value);
    // já entrou: não há mais o que reenviar
    $this->actingAs($admin)->postJson("/api/v1/platform/organizations/{$org->id}/resend-welcome")->assertStatus(409);
    // não há mais pedido de cadastro de barbearia pela página
    $this->actingAs($lia)->postJson('/api/v1/me/organization-requests', ['name' => 'X', 'subdomain' => 'xyz'])->assertNotFound();
});

it('H1–H6: o endereço decide o lugar (BarberVix x barbearia)', function () {
    config(['tenancy.hosts' => true, 'app.frontend_url' => 'http://barbervix.barbervix.com.br']);
    ['owner' => $admin] = makeOrganization('Vixforge Interna', 'admin@vixforge.test');
    Artisan::call('barbervix:platform-admin', ['email' => 'admin@vixforge.test']);
    ['org' => $other] = makeOrganization('Navalha Norte');
    $platform = 'http://barbervix.barbervix.com.br/api/v1';
    $centro = 'http://barbearia-centro.barbervix.com.br/api/v1';
    $norte = 'http://navalha-norte.barbervix.com.br/api/v1';

    // H1: o que cada endereço é
    $this->getJson("{$platform}/public/site-host")->assertJsonPath('data.kind', 'platform')->assertJsonPath('data.subdomain', null);
    $this->getJson("{$centro}/public/site-host")->assertJsonPath('data.kind', 'tenant')->assertJsonPath('data.subdomain', 'barbearia-centro');
    $this->getJson('http://nada.barbervix.com.br/api/v1/public/site-host')->assertJsonPath('data.kind', 'unknown');

    // A1: cadastro de profissional e pedido de entrada só no endereço de uma barbearia
    $this->withHeaders(SPA)->postJson("{$platform}/auth/signup", ['name' => 'Rafa', 'email' => 'rafa@exemplo.com', 'password' => 'Navalha2026', 'accept_terms' => true])->assertNotFound();
    $this->withHeaders(SPA)->postJson("{$norte}/auth/signup", ['name' => 'Rafa', 'email' => 'rafa@exemplo.com', 'password' => 'Navalha2026', 'accept_terms' => true])->assertStatus(202);
    Mail::assertQueued(AccountSignupMail::class, fn ($m) => str_starts_with($m->link, 'http://navalha-norte.barbervix.com.br'));

    // H2: no endereço do BarberVix só entra a equipe BarberVix (conferido depois da senha)
    $this->withHeaders(SPA)->postJson("{$platform}/auth/login", ['email' => $this->owner->email, 'password' => 'errada'])->assertStatus(401);
    $this->withHeaders(SPA)->postJson("{$platform}/auth/login", ['email' => $this->owner->email, 'password' => 'Senha12345'])
        ->assertForbidden()->assertJsonPath('error.code', 'wrong_address');
    $this->assertGuest('web');
    $this->withHeaders(SPA)->postJson("{$centro}/auth/login", ['email' => $this->owner->email, 'password' => 'Senha12345'])->assertOk();
    auth()->guard('web')->logout();
    $this->withHeaders(SPA)->postJson("{$platform}/auth/login", ['email' => 'admin@vixforge.test', 'password' => 'Senha12345'])->assertOk();
    auth()->guard('web')->logout();
    $this->withHeaders(SPA)->postJson('http://nada.barbervix.com.br/api/v1/auth/login', ['email' => 'admin@vixforge.test', 'password' => 'Senha12345'])->assertNotFound();
    $this->flushHeaders();

    // H3: painel da barbearia só no endereço dela
    $this->actingAs($this->owner)->getJson($centro.'/organizations/'.$this->org->id.'/home')->assertOk();
    $this->actingAs($this->owner)->getJson($platform.'/organizations/'.$this->org->id.'/home')->assertNotFound();
    $this->actingAs($this->owner)->getJson($norte.'/organizations/'.$this->org->id.'/home')->assertNotFound();

    // H4: painel de clientes só no endereço do BarberVix
    $this->actingAs($admin)->getJson("{$platform}/platform/organizations")->assertOk();
    $this->actingAs($admin)->getJson("{$centro}/platform/organizations")->assertNotFound();

    // H6: "quem sou eu" mostra só a barbearia do endereço
    $me = $this->actingAs($admin)->getJson("{$centro}/me")->assertOk();
    expect($me->json('data.organizations'))->toBe([])->and($me->json('data.user.platform_admin'))->toBeFalse();
    expect(collect($this->actingAs($admin)->getJson("{$platform}/me")->json('data.organizations'))->count())->toBe(0)
        ->and($this->actingAs($admin)->getJson("{$platform}/me")->json('data.user.platform_admin'))->toBeTrue();
    expect(collect($this->actingAs($this->owner)->getJson("{$centro}/me")->json('data.organizations'))->pluck('id')->all())->toBe([$this->org->id]);

    // J1: pedido de entrada só no endereço de uma barbearia
    $pro = User::create(['name' => 'Rafa Tesoura', 'email' => 'rafa2@exemplo.com', 'password' => 'Senha12345', 'status' => 'active']);
    $this->actingAs($pro)->postJson("{$norte}/me/join-requests", ['address' => 'barbearia-centro'])->assertCreated()
        ->assertJsonPath('data.join_requests.0.organization.name', 'Navalha Norte');
    $this->actingAs($pro)->postJson("{$platform}/me/join-requests", [])->assertNotFound();
    expect($other->id)->not->toBe($this->org->id);
});

it('E1: e-mails vão pela fila, cifrados e depois do commit; o modelo leva a marca', function () {
    $mail = new ClientSignupMail('Ana', 'Barbearia Centro', 'https://x.test/cliente/confirmar/abc', MailBrand::forOrganization($this->org));
    expect($mail)->toBeInstanceOf(ShouldQueue::class)
        ->and($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail->afterCommit)->toBeTrue();
    $html = $mail->render();
    expect($html)->toContain('Barbearia Centro')->toContain('https://x.test/cliente/confirmar/abc')->toContain('Confirmar cadastro');
});

it('E2: retenção apaga fichas vencidas e o que foi digitado', function () {
    EmailToken::issue(EmailToken::CLIENT_SIGNUP, 1, organizationId: $this->org->id, payload: ['name' => 'X', 'email' => 'x@exemplo.com', 'phone' => null]);
    $this->travel(2)->hours();
    Artisan::call('barbervix:prune-email-tokens');
    expect(EmailToken::query()->first()->payload)->toBeNull();
    $this->travel(8)->days();
    Artisan::call('barbervix:prune-email-tokens');
    expect(EmailToken::query()->count())->toBe(0);
});
