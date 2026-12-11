<?php

namespace App\Actions\Accounts;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Mail\PasswordResetMail;
use App\Models\EmailToken;
use App\Models\User;
use App\Support\Links;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\Mail;

/**
 * Esqueci a senha (1.37, R1–R4): link de 60 minutos, uso único, mesma resposta para qualquer e-mail.
 * Ao criar a senha nova, os links anteriores e os acessos por token deixam de valer.
 */
final class PasswordReset
{
    public const VALID_MINUTES = 60;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AccountSignup $signup,
    ) {}

    public function request(string $email): void
    {
        $user = User::findByEmail(mb_strtolower(trim($email)));
        if ($user === null || ! $user->isActive() || $user->mirror) {
            return;
        }
        Tenancy::centralDb()->transaction(function () use ($user) {
            EmailToken::query()->where('purpose', EmailToken::PASSWORD_RESET)->where('user_id', $user->id)->whereNull('used_at')
                ->update(['used_at' => now()]);
            [, $token] = EmailToken::issue(EmailToken::PASSWORD_RESET, self::VALID_MINUTES, userId: $user->id);
            Mail::to($user->email)->send(new PasswordResetMail(explode(' ', $user->name)[0], Links::app('/nova-senha/'.$token)));
            $this->audit->record('auth.password_reset_requested', $user, actorUserId: $user->id);
        });
    }

    public function reset(string $token, string $password): User
    {
        $user = Tenancy::centralDb()->transaction(function () use ($token, $password) {
            $row = EmailToken::findUsable(EmailToken::PASSWORD_RESET, $token)
                ?? throw new BusinessRuleException('invalid_token', 'Link inválido ou vencido. Peça um novo.', 410);
            $row->consume();
            $user = User::query()->whereKey($row->user_id)->lockForUpdate()->first();
            if ($user === null || ! $user->isActive()) {
                throw new BusinessRuleException('account_unavailable', 'Esta conta não está disponível. Fale com o suporte.', 403);
            }
            $user->forceFill(['password' => $password, 'must_change_password' => false, 'email_verified_at' => $user->email_verified_at ?? now()])->save();
            $user->tokens()->delete();
            EmailToken::query()->where('purpose', EmailToken::PASSWORD_RESET)->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
            $this->audit->record('auth.password_reset', $user, actorUserId: $user->id);

            return $user;
        });
        $this->signup->login($user);

        return $user;
    }
}
