<?php

namespace App\Http\Resources;

use App\Actions\Members\InviteMember;
use App\Models\MemberInvitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Convite visto pela gestão da equipe (members.manage).
 *
 * @mixin MemberInvitation
 */
final class InvitationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => ['id' => $this->role->id, 'key' => $this->role->key, 'name' => $this->role->name],
            'all_units' => $this->all_units,
            'units' => $this->units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'status' => $this->effectiveStatus(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'allowed_actions' => app(InviteMember::class)->allowedActions($this->resource),
        ];
    }
}
