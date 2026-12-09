<?php

namespace App\Support;

use App\Models\Professional;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/** Link assinado e com validade para a foto de perfil (1.19b, P3 e P5). */
final class UserPhoto
{
    public const VALID_HOURS = 24;

    /**
     * Fotos dos profissionais, pelo acesso ligado a cada um.
     *
     * @param  list<string>  $professionalIds
     * @return array<string, string|null>
     */
    public static function forProfessionals(array $professionalIds, bool $forTv = false): array
    {
        if ($professionalIds === []) {
            return [];
        }

        return Professional::query()->with('membership.user')->whereIn('id', $professionalIds)->get()
            ->mapWithKeys(fn (Professional $p) => [$p->id => self::url($p->membership?->user, $forTv)])->all();
    }

    public static function url(?User $user, bool $forTv = false): ?string
    {
        if ($user === null || $user->photo_path === null) {
            return null;
        }
        if ($forTv && $user->photo_visibility !== 'team_and_tv') {
            return null;
        }
        // Validade arredondada à hora: o mesmo link dentro da hora deixa o navegador usar o cache.
        $expires = now()->startOfHour()->addHours(self::VALID_HOURS + 1);

        return URL::temporarySignedRoute('photos.show', $expires, [
            'user' => $user->id,
            'v' => $user->photo_updated_at?->getTimestamp() ?? 0,
        ], absolute: false);
    }
}
