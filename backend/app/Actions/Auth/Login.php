<?php

namespace App\Actions\Auth;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\Tenancy\HostScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

final class Login
{
    /** Hash usado quando o e-mail não existe, para igualar o tempo de resposta (evita enumeração). */
    private static ?string $dummyHash = null;

    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(string $email, string $password): User
    {
        $user = User::findByEmail($email);
        $valid = Hash::check($password, $user->password ?? (self::$dummyHash ??= Hash::make('barbervix-dummy')));

        if (! $user || ! $valid || ! $user->isActive()) {
            if ($user) {
                $this->audit->record('auth.login_failed', $user, actorUserId: null);
            }

            // Mensagem única: não revela se o e-mail existe ou se a conta está desativada.
            throw new BusinessRuleException('invalid_credentials', 'E-mail ou senha incorretos.', 401);
        }

        HostScope::assertCanSignIn($user); // H2: depois da senha, para não revelar nada a quem não a sabe

        if (Hash::needsRehash($user->password)) {
            $user->password = $password;
        }

        $user->last_login_at = now();
        $user->save();

        Auth::guard('web')->login($user);
        request()->session()->regenerate();

        $this->audit->record('auth.login', $user, actorUserId: $user->id);

        return $user;
    }
}
