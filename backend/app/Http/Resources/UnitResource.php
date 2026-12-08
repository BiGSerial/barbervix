<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Unit */
final class UnitResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(TenantContext::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'phone' => $this->phone,
            'address_line' => $this->address_line,
            'city' => $this->city,
            'state' => $this->state,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'checkin_radius_m' => $this->checkin_radius_m,
            'slot_interval_min' => $this->slot_interval_min,
            'late_tolerance_min' => $this->late_tolerance_min,
            'checkin_deadline_min' => $this->checkin_deadline_min,
            'appointment_priority' => $this->appointment_priority,
            'panel_name_format' => $this->panel_name_format,
            'status' => $this->status,
            'allowed_actions' => $context->can(Permission::UnitsManage) ? ['update'] : [],
        ];
    }
}
