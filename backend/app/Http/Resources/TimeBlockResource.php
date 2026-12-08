<?php

namespace App\Http\Resources;

use App\Domain\Access\Permission;
use App\Models\TimeBlock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TimeBlock */
final class TimeBlockResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $context = app(TenantContext::class);
        $permission = in_array($this->kind, TimeBlock::PERSONAL_KINDS, true) ? Permission::SchedulesManage : Permission::BlocksManage;
        $canManage = $context->can($permission);
        $tz = $this->unit->timezone ?? $this->professional?->units->first()->timezone ?? 'America/Sao_Paulo';
        $start = $this->starts_at->setTimezone($tz);
        $end = $this->ends_at->setTimezone($tz);

        if ($this->all_day) {
            $last = $end->copy()->subDay();
            $period = $start->isSameDay($last)
                ? $start->translatedFormat('d/m/Y')
                : $start->translatedFormat('d/m/Y').' a '.$last->translatedFormat('d/m/Y');
        } else {
            $period = $start->isSameDay($end)
                ? $start->format('d/m/Y').', '.$start->format('H:i').' às '.$end->format('H:i')
                : $start->format('d/m/Y H:i').' a '.$end->format('d/m/Y H:i');
        }

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'kind_label' => TimeBlock::label($this->kind),
            'unit' => $this->unit ? ['id' => $this->unit->id, 'name' => $this->unit->name] : null,
            'professional' => $this->professional ? ['id' => $this->professional->id, 'name' => $this->professional->display_name] : null,
            'station' => $this->station ? ['id' => $this->station->id, 'name' => $this->station->name] : null,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'all_day' => $this->all_day,
            'period_label' => $period,
            // Observação só para quem gerencia (pode conter informação pessoal).
            'note' => $canManage ? $this->note : null,
            'allowed_actions' => $canManage ? ['delete'] : [],
        ];
    }
}
