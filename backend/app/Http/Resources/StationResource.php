<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\Station;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Station */
final class StationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'unit_id' => $this->unit_id,
            'name' => $this->name,
            'sector' => $this->sector,
            'status' => $this->status,
            'allowed_actions' => app(TenantContext::class)->can(Permission::UnitsManage) ? ['update'] : [],
        ];
    }
}
