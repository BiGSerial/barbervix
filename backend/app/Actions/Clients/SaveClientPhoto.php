<?php

namespace App\Actions\Clients;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Client;
use App\Models\User;
use App\Support\Images\ImageSanitizer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Foto do cliente no painel da TV (1.35, regras CF1–CF6): só com o consentimento do cliente, registrado
 * por quem cadastrou (quem e quando). Remover a foto retira o consentimento e apaga o arquivo na hora.
 */
final class SaveClientPhoto
{
    public const SIDE = 512;

    public const DISK = 'local';

    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    public function store(Client $client, UploadedFile $file, User $actor): Client
    {
        $this->authorize();
        $jpeg = ImageSanitizer::square($file, self::SIDE);
        $path = "client-photos/{$client->organization_id}/".Str::uuid7().'.jpg';
        Storage::disk(self::DISK)->put($path, $jpeg);
        try {
            return $this->replace($client, $path, $actor);
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }
    }

    public function remove(Client $client, User $actor): Client
    {
        $this->authorize();

        return $this->replace($client, null, $actor);
    }

    private function replace(Client $client, ?string $path, User $actor): Client
    {
        $old = null;
        $fresh = DB::transaction(function () use ($client, $path, $actor, &$old) {
            $locked = Client::query()->lockForUpdate()->findOrFail($client->id);
            $old = $locked->photo_path;
            $locked->forceFill([
                'photo_path' => $path,
                'photo_updated_at' => $path === null ? null : now(),
                // CF2: cada envio confirma o consentimento de novo (quem e quando).
                'photo_consent_at' => $path === null ? null : now(),
                'photo_consent_by' => $path === null ? null : $actor->id,
            ])->save();
            // CF5: sem nome nem imagem na auditoria; só o fato.
            $this->audit->record($path === null ? 'client.photo_removed' : ($old === null ? 'client.photo_consented' : 'client.photo_changed'), $locked);

            return $locked;
        });
        if ($old !== null) {
            Storage::disk(self::DISK)->delete($old);
        }

        return $fresh;
    }

    private function authorize(): void
    {
        if (! $this->context->can(Permission::ClientsManage)) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para esta ação.', 403);
        }
    }
}
