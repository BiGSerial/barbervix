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
            'allowed_actions' => $context->can(Permission::ClientsManage) ? ['update'] : [],
        ];
    }
}
