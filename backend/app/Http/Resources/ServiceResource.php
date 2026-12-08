<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Service */
final class ServiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(TenantContext::class);
        $accessible = $context->accessibleUnitIds();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'duration_min' => $this->duration_min,
            'buffer_min' => $this->buffer_min,
            'price_cents' => $this->price_cents,
            'price_label' => Money::format($this->price_cents),
            'status' => $this->status,
            // Só as unidades que a pessoa acessa.
            'units' => $this->units
                ->filter(fn (Unit $u) => $accessible === null || in_array($u->id, $accessible, true))
                ->map(function (Unit $u) {
                    /** @var object{price_cents: int|null} $pivot */
                    $pivot = $u->getRelation('pivot');
                    $effective = $pivot->price_cents ?? $this->price_cents;

                    return [
                        'id' => $u->id,
                        'name' => $u->name,
                        'price_cents' => $pivot->price_cents,
                        'effective_price_cents' => $effective,
                        'effective_price_label' => Money::format($effective),
                    ];
                })->values(),
            'allowed_actions' => $context->can(Permission::ServicesManage) ? ['update'] : [],
        ];
    }
}
