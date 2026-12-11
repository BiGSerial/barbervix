<?php

namespace App\Actions\Users;

use App\Models\User;
use App\Support\Images\ImageSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Foto de perfil da conta (1.19b, P1–P6).
 *
 * A imagem nunca é guardada como veio: é decodificada, cortada em quadrado, reduzida e regravada
 * como JPEG. Isso descarta EXIF, GPS, aparelho e qualquer conteúdo escondido (P2).
 */
final class SaveUserPhoto
{
    public const SIDE = 512;

    public const DISK = 'local';

    public const VISIBILITIES = ['team', 'team_and_tv'];

    public function store(User $user, UploadedFile $file): User
    {
        $jpeg = $this->sanitize($file);
        $path = "photos/{$user->id}/".Str::uuid7().'.jpg';
        Storage::disk(self::DISK)->put($path, $jpeg);

        try {
            return $this->replace($user, $path);
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }
    }

    public function remove(User $user): User
    {
        return $this->replace($user, null);
    }

    public function visibility(User $user, string $visibility): User
    {
        $user->forceFill(['photo_visibility' => $visibility, 'photo_visibility_at' => now()])->save();

        return $user;
    }

    private function replace(User $user, ?string $path): User
    {
        $old = null;
        $fresh = DB::transaction(function () use ($user, $path, &$old) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $old = $locked->photo_path;
            $locked->forceFill(['photo_path' => $path, 'photo_updated_at' => now()])->save();

            return $locked;
        });
        if ($old !== null) {
            Storage::disk(self::DISK)->delete($old); // P4: o arquivo anterior some na hora
        }

        return $fresh;
    }

    private function sanitize(UploadedFile $file): string
    {
        return ImageSanitizer::square($file, self::SIDE);
    }
}
