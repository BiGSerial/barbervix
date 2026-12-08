<?php

namespace App\Actions\Users;

use App\Domain\Preferences\UserPreferences;
use App\Models\User;

/** Salva preferências de exibição da própria pessoa (sem efeito em regras de negócio). */
final class UpdatePreferences
{
    /**
     * @param  array<string, mixed>  $changes  já validados (PreferencesRequest)
     * @return array<string, mixed>
     */
    public function __invoke(User $user, array $changes): array
    {
        $merged = UserPreferences::resolve(array_merge(UserPreferences::resolve($user->preferences), $changes));
        $user->forceFill(['preferences' => $merged])->save();

        return $merged;
    }
}
