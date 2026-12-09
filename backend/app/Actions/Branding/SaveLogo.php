<?php

namespace App\Actions\Branding;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Troca ou remove o logo da organização.
 *
 * Segurança/LGPD: a imagem enviada nunca é guardada como veio. Ela é decodificada
 * e regravada como PNG (máx. 512 px), o que descarta metadados (EXIF, GPS, autor)
 * e qualquer conteúdo escondido no arquivo. Fica em disco privado e só é servida
 * pela API, com tipo fixo.
 */
final class SaveLogo
{
    public const MAX_SIDE = 512;

    public const DISK = 'local';

    public function __construct(private readonly AuditLogger $audit) {}

    public function store(Organization $organization, UploadedFile $file): Organization
    {
        $png = $this->sanitize($file);
        $path = "branding/{$organization->id}/".Str::uuid7().'.png';
        Storage::disk(self::DISK)->put($path, $png);

        try {
            return $this->replace($organization, $path, 'organization.logo_updated');
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }
    }

    public function remove(Organization $organization): Organization
    {
        return $this->replace($organization, null, 'organization.logo_removed');
    }

    private function replace(Organization $organization, ?string $path, string $action): Organization
    {
        $old = null;
        $org = Tenancy::centralDb()->transaction(function () use ($organization, $path, $action, &$old) {
            return DB::transaction(function () use ($organization, $path, $action, &$old) {
                $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
                $old = $org->logo_path;
                $org->logo_path = $path;
                $org->logo_updated_at = now();
                $org->save();
                $this->audit->record($action, $org, ['logo' => $old !== null], ['logo' => $path !== null]);

                return $org;
            });
        });

        if ($old !== null) {
            Storage::disk(self::DISK)->delete($old);
        }

        return $org;
    }

    private function sanitize(UploadedFile $file): string
    {
        $contents = (string) file_get_contents($file->getRealPath());
        $source = @imagecreatefromstring($contents);
        if (! $source instanceof GdImage) {
            throw new BusinessRuleException('invalid_image', 'Não conseguimos ler esta imagem. Envie um PNG, JPG ou WebP.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($w, $h);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        imagepng($canvas, null, 9);

        return (string) ob_get_clean();
    }
}
