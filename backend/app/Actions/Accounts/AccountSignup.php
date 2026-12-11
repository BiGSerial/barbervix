<?php

namespace App\Actions\Accounts;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Mail\AccountExistsMail;
use App\Mail\AccountSignupMail;
use App\Mail\MailBrand;
use App\Models\EmailToken;
use App\Models\Organization;
use App\Models\User;
use App\Support\Links;
use App\Support\Tenancy\HostScope;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenancyIndex;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Conta própria do profissional (1.37, A1–A5): criada pela página da barbearia em que ele quer
 * trabalhar. A conta só nasce quando o e-mail é confirmado; a resposta da tela é a mesma para
 * e-mail novo ou já cadastrado (sem revelar quem tem conta). Confirmada, vira na hora um pedido
 * para entrar na equipe dessa barbearia (J1). A mesma conta serve em outras barbearias.
 * O dono da barbearia não se cadastra aqui: quem cria é a BarberVix (P1).
 */
final class AccountSignup
{
    public const VALID_MINUTES = 24 * 60;

    public function __construct(private readonly AuditLogger $audit) {}

    public function request(Organization $org, string $name, string $email, string $password): void
    {
        $email = mb_strtolower(trim($email));
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        $brand = MailBrand::forOrganization($org);
        if (User::findByEmail($email) !== null) {
            Mail::to($email)->send(new AccountExistsMail(Links::site($org, '/entrar'), Links::site($org, '/esqueci-senha'), $brand));

            return;
        }
        [, $token] = EmailToken::issue(EmailToken::ACCOUNT_SIGNUP, self::VALID_MINUTES, organizationId: $org->id, payload: [
            'name' => $name, 'email' => $email, 'password' => Hash::make($password),
        ]);
        Mail::to($email)->send(new AccountSignupMail(explode(' ', $name)[0], Links::site($org, '/confirmar-conta/'.$token), $brand));
    }

    /**
     * A2: confirma, cria a conta (e-mail já verificado), entra e pede para entrar na equipe.
     *
     * @return array{user: User, join_requested: bool}
     */
    public function confirm(string $token, JoinRequests $joins): array
    {
        $result = Tenancy::centralDb()->transaction(function () use ($token) {
            $row = EmailToken::findUsable(EmailToken::ACCOUNT_SIGNUP, $token)
                ?? throw new BusinessRuleException('invalid_token', 'Link inválido ou vencido. Faça o cadastro de novo.', 410);
            /** @var array{name: string, email: string, password: string} $data */
            $data = $row->payload;
            $orgId = $row->organization_id;
            $row->consume();
            if (User::findByEmail($data['email']) !== null) {
                throw new BusinessRuleException('account_exists', 'Este e-mail já tem conta. Entre com ela.', 409);
            }
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'], 'must_change_password' => false, 'status' => User::STATUS_ACTIVE]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->audit->record('user.registered', $user, null, [], actorUserId: $user->id);

            return ['user' => $user, 'organization_id' => $orgId];
        });

        $this->login($result['user']);

        $org = $result['organization_id'] === null ? null : Organization::query()->find($result['organization_id']);
        $requested = false;
        if ($org?->subdomain !== null && ! in_array($org->id, TenancyIndex::pendingInvitations((string) $result['user']->email_hash), true)) {
            try {
                $joins->submit($result['user'], $org->subdomain, null);
                $requested = true;
            } catch (BusinessRuleException) {
                // barbearia fora do ar ou pedido já existente: a tela mostra o caminho normal
            }
        }

        return ['user' => $result['user'], 'join_requested' => $requested];
    }

    public function login(User $user): void
    {
        HostScope::assertCanSignIn($user);
        Auth::guard('web')->login($user);
        if (request()->hasSession()) {
            request()->session()->regenerate();
        }
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, actorUserId: $user->id);
    }
}
