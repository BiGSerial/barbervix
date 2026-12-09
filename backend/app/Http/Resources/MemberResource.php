<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\Membership;
use App\Support\Tenancy\TenantContext;
use App\Support\UserPhoto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Membership */
final class MemberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(TenantContext::class);
        $actor = $context->membership();
        $canManage = $context->can(Permission::MembersManage)
            && $actor->id !== $this->id
            && $this->role->isSubsetOf($actor->role);

        return [
            'id' => $this->id,
            'user' => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'photo_url' => UserPhoto::url($this->user), // 1.19b
                // Minimização (LGPD): e-mail da equipe só para quem administra a equipe.
                'email' => $context->can(Permission::MembersManage) ? $this->user->email : null,
            ],
            'role' => ['id' => $this->role->id, 'key' => $this->role->key, 'name' => $this->role->name],
            'all_units' => $this->all_units,
            'units' => $this->units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'status' => $this->status,
            'is_me' => $actor->id === $this->id,
            'allowed_actions' => $canManage
                ? ['update', $this->status === Membership::STATUS_ACTIVE ? 'disable' : 'enable']
                : [],
        ];
    }
}
