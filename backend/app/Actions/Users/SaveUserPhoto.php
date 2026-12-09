<?php

namespace App\Actions\Users;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use GdImage;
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
        $contents = (string) file_get_contents($file->getRealPath());
        $source = @imagecreatefromstring($contents);
        if (! $source instanceof GdImage) {
            throw new BusinessRuleException('invalid_image', 'Não conseguimos ler esta imagem. Envie uma foto PNG, JPG ou WebP.', 422);
        }
        $source = $this->applyOrientation($source, $contents);

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $x = intdiv($width - $side, 2);
        $y = intdiv($height - $side, 2);
        $out = min(self::SIDE, $side);

        $canvas = imagecreatetruecolor($out, $out);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255)); // fundo para PNG transparente
        imagecopyresampled($canvas, $source, 0, 0, $x, $y, $out, $out, $side, $side);

        ob_start();
        imagejpeg($canvas, null, 85);

        return (string) ob_get_clean();
    }

    /** Foto de celular "deitada": gira conforme o EXIF antes de descartá-lo (P2). */
    private function applyOrientation(GdImage $image, string $contents): GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($contents, "\xFF\xD8")) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($contents));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }
}
