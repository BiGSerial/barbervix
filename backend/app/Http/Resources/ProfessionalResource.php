<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Professional */
final class ProfessionalResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(TenantContext::class);
        $accessible = $context->accessibleUnitIds();
        $actions = [];
        if ($context->can(Permission::ProfessionalsManage)) {
            $actions[] = 'update';
        }
        if ($context->can(Permission::SchedulesManage)) {
            $actions[] = 'schedule';
            $actions[] = 'time_off';
        }

        return [
            'id' => $this->id,
            'display_name' => $this->display_name,
            'status' => $this->status,
            'member' => $this->membership?->user ? [
                'id' => $this->membership->id,
                'name' => $this->membership->user->name,
            ] : null,
            'units' => $this->units
                ->filter(fn (Unit $u) => $accessible === null || in_array($u->id, $accessible, true))
                ->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'services' => $this->services->sortBy('name')->map(function (Service $s) {
                /** @var object{duration_min: int|null} $pivot */
                $pivot = $s->getRelation('pivot');

                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'custom_duration_min' => $pivot->duration_min,
                    'duration_min' => $pivot->duration_min ?? $s->duration_min,
                ];
            })->values(),
            'allowed_actions' => $actions,
        ];
    }
}
