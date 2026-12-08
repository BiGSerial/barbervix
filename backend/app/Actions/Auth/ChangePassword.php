<?php

namespace App\Actions\Auth;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class ChangePassword
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(User $user, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw new BusinessRuleException('invalid_current_password', 'Senha atual incorreta.');
        }

        if (Hash::check($newPassword, $user->password)) {
            throw new BusinessRuleException('password_reused', 'A nova senha precisa ser diferente da atual.');
        }

        DB::transaction(function () use ($user, $newPassword): void {
            $user->password = $newPassword;
            $user->must_change_password = false;
            $user->save();

            // Tokens de API são revogados. As demais sessões web caem sozinhas: o middleware
            // AuthenticateSession compara o hash da senha guardado em cada sessão com o atual.
            $user->tokens()->delete();

            $this->audit->record('auth.password_changed', $user, actorUserId: $user->id);
        });
    }
}
