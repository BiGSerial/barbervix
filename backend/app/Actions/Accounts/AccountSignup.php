<?php

namespace App\Actions\Accounts;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Mail\AccountExistsMail;
use App\Mail\AccountSignupMail;
use App\Models\EmailToken;
use App\Models\User;
use App\Support\Links;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Conta própria no BarberVix (1.37, A1–A5): profissional ou dono de barbearia se cadastra pela
 * página do BarberVix. A conta só nasce quando o e-mail é confirmado; a resposta da tela é a mesma
 * para e-mail novo ou já cadastrado (sem revelar quem tem conta).
 */
final class AccountSignup
{
    public const VALID_MINUTES = 24 * 60;

    public const INTENTS = ['professional', 'barbershop'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function request(string $name, string $email, string $password, string $intent, ?string $site): void
    {
        $email = mb_strtolower(trim($email));
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        if (User::findByEmail($email) !== null) {
            Mail::to($email)->send(new AccountExistsMail(Links::app('/entrar'), Links::app('/esqueci-senha')));

            return;
        }
        [, $token] = EmailToken::issue(EmailToken::ACCOUNT_SIGNUP, self::VALID_MINUTES, payload: [
            'name' => $name, 'email' => $email, 'password' => Hash::make($password), 'intent' => $intent, 'site' => $site,
        ]);
        Mail::to($email)->send(new AccountSignupMail(explode(' ', $name)[0], Links::app('/confirmar-conta/'.$token)));
    }

    /**
     * A2: confirma, cria a conta (e-mail já verificado) e entra.
     *
     * @return array{user: User, intent: string, site: string|null}
     */
    public function confirm(string $token): array
    {
        $result = Tenancy::centralDb()->transaction(function () use ($token) {
            $row = EmailToken::findUsable(EmailToken::ACCOUNT_SIGNUP, $token)
                ?? throw new BusinessRuleException('invalid_token', 'Link inválido ou vencido. Faça o cadastro de novo.', 410);
            /** @var array{name: string, email: string, password: string, intent: string, site: string|null} $data */
            $data = $row->payload;
            $row->consume();
            if (User::findByEmail($data['email']) !== null) {
                throw new BusinessRuleException('account_exists', 'Este e-mail já tem conta. Entre com ela.', 409);
            }
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'], 'must_change_password' => false, 'status' => User::STATUS_ACTIVE]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->audit->record('user.registered', $user, null, ['intent' => $data['intent']], actorUserId: $user->id);

            return ['user' => $user, 'intent' => $data['intent'], 'site' => $data['site'] ?? null];
        });

        $this->login($result['user']);

        return $result;
    }

    public function login(User $user): void
    {
        Auth::guard('web')->login($user);
        if (request()->hasSession()) {
            request()->session()->regenerate();
        }
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record('auth.login', $user, actorUserId: $user->id);
    }
}
