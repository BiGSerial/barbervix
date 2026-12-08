<?php

namespace App\Actions\TimeBlocks;

use App\Actions\Professionals\SaveProfessional;
use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\Station;
use App\Models\TimeBlock;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Cria ou remove folga/férias/ausência/bloqueio/feriado. Regras B1–B5. */
final class SaveTimeBlock
{
    public const MAX_DAYS = 366;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly SaveProfessional $professionals,
    ) {}

    /** @param  array<string, mixed>  $data  validado por TimeBlockRequest */
    public function create(array $data, string $actorId): TimeBlock
    {
        $kind = (string) $data['kind'];
        $unit = isset($data['unit_id']) ? ($this->context->accessibleUnit((string) $data['unit_id'])
            ?? throw new BusinessRuleException('unit_not_found', 'Unidade não encontrada ou fora do seu acesso.')) : null;
        $professional = isset($data['professional_id']) ? $this->findProfessional((string) $data['professional_id']) : null;
        $station = null;

        if (isset($data['station_id'])) {
            if ($unit === null) {
                throw new BusinessRuleException('unit_required', 'Informe a unidade da cadeira.');
            }
            $station = Station::query()->where('unit_id', $unit->id)->whereKey((string) $data['station_id'])->first()
                ?? throw new BusinessRuleException('station_not_found', 'Cadeira não encontrada nesta unidade.');
        }

        if (in_array($kind, TimeBlock::PERSONAL_KINDS, true) && $professional === null) {
            throw new BusinessRuleException('professional_required', TimeBlock::label($kind).' precisa de um profissional.');
        }
        if ($kind === 'holiday' && ($unit === null || $professional !== null || $station !== null)) {
            throw new BusinessRuleException('holiday_scope', 'Feriado ou fechamento vale para a unidade inteira: informe só a unidade.');
        }
        if ($unit === null && $professional === null) {
            throw new BusinessRuleException('scope_required', 'Informe a unidade ou o profissional.');
        }
        if ($unit !== null && $professional !== null && ! $professional->units()->where('units.id', $unit->id)->exists()) {
            throw new BusinessRuleException('professional_not_in_unit', "{$professional->display_name} não atende em {$unit->name}.");
        }

        $tz = $this->timezone($unit, $professional);
        $allDay = (bool) ($data['all_day'] ?? false);
        if ($allDay) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', (string) $data['start_date'], $tz);
            $end = CarbonImmutable::createFromFormat('!Y-m-d', (string) $data['end_date'], $tz);
            if (! $start || ! $end) {
                throw new BusinessRuleException('invalid_date', 'Data inválida.');
            }
            $end = $end->addDay();
        } else {
            $start = CarbonImmutable::createFromFormat('Y-m-d\TH:i', (string) $data['starts_at'], $tz);
            $end = CarbonImmutable::createFromFormat('Y-m-d\TH:i', (string) $data['ends_at'], $tz);
            if (! $start || ! $end) {
                throw new BusinessRuleException('invalid_date', 'Data ou hora inválida.');
            }
        }
        if ($end <= $start) {
            throw new BusinessRuleException('invalid_period', 'O fim precisa ser depois do início.');
        }
        if ($start->diffInDays($end) > self::MAX_DAYS) {
            throw new BusinessRuleException('period_too_long', 'O período pode ter no máximo 366 dias.');
        }

        return DB::transaction(function () use ($kind, $unit, $professional, $station, $start, $end, $allDay, $data, $actorId) {
            $block = TimeBlock::create([
                'kind' => $kind,
                'unit_id' => $unit?->id,
                'professional_id' => $professional?->id,
                'station_id' => $station?->id,
                'starts_at' => $start->utc(),
                'ends_at' => $end->utc(),
                'all_day' => $allDay,
                'note' => isset($data['note']) ? trim((string) $data['note']) ?: null : null,
                'created_by' => $actorId,
            ]);
            $this->audit->record('time_block.created', $block, null, $this->describe($block), $unit?->id);

            return $block->load(['unit', 'professional', 'station']);
        });
    }

    public function delete(TimeBlock $block): void
    {
        DB::transaction(function () use ($block) {
            $this->audit->record('time_block.deleted', $block, $this->describe($block), null, $block->unit_id);
            $block->delete();
        });
    }

    /** Pode ver/alterar este bloqueio? (unidade ou profissional dentro do acesso da pessoa) */
    public function inScope(TimeBlock $block): bool
    {
        if ($block->unit_id !== null) {
            return $this->context->accessibleUnit($block->unit_id) !== null;
        }
        $professional = Professional::query()->find($block->professional_id);

        return $professional !== null && $this->professionals->canManage($professional);
    }

    private function findProfessional(string $id): Professional
    {
        $p = Professional::query()->find($id);
        if (! $p || ! $this->professionals->canManage($p)) {
            throw new BusinessRuleException('professional_not_found', 'Profissional não encontrado ou fora do seu acesso.');
        }

        return $p;
    }

    private function timezone(?Unit $unit, ?Professional $professional): string
    {
        return $unit->timezone
            ?? $professional?->units()->orderBy('name')->value('timezone')
            ?? 'America/Sao_Paulo';
    }

    /** @return array<string, mixed> */
    private function describe(TimeBlock $b): array
    {
        return [
            'kind' => TimeBlock::label($b->kind),
            'starts_at' => $b->starts_at->toIso8601String(),
            'ends_at' => $b->ends_at->toIso8601String(),
            'unit_id' => $b->unit_id,
            'professional_id' => $b->professional_id,
            'station_id' => $b->station_id,
        ];
    }
}
