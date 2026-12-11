<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\Client;
use App\Support\Contact\Phone;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Client — servido só para quem tem clients.view. */
final class ClientResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(TenantContext::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'display_name' => $this->display_name,
            'phone' => $this->phone,
            'phone_label' => $this->phone ? Phone::format($this->phone) : null,
            'email' => $this->email,
            'status' => $this->status,
            // 1.37: veio pela página da barbearia; pediu exclusão pela área do cliente
            'site_signup' => $this->site_signup_at !== null,
            'deletion_requested' => $this->deletion_requested_at !== null,
            // 1.35: foto só existe com consentimento (CF1); o arquivo vem por rota própria.
            'photo' => $this->photo_path === null ? null : [
                'version' => $this->photo_updated_at?->getTimestamp(),
                'consent_label' => 'Autorizada em '.$this->photo_consent_at?->setTimezone('America/Sao_Paulo')->format('d/m/Y'),
            ],
            'allowed_actions' => $context->can(Permission::ClientsManage) ? ['update'] : [],
        ];
    }
}
