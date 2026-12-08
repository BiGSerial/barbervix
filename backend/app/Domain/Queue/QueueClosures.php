<?php

namespace App\Domain\Queue;

use App\Models\QueueClosure;
use App\Models\Unit;
use Carbon\CarbonImmutable;

/** Encerramentos em vigor hoje numa unidade (1.18, F1–F5). */
final class QueueClosures
{
    /** @param  array<string, QueueClosure>  $professionals */
    private function __construct(
        public readonly ?QueueClosure $unit,
        public readonly array $professionals,
    ) {}

    public static function today(Unit $unit, ?CarbonImmutable $now = null): self
    {
        $date = self::businessDate($unit, $now);
        $open = QueueClosure::query()->with('closer')->where('unit_id', $unit->id)
            ->whereDate('business_date', $date)->whereNull('reopened_at')->get();

        return new self(
            $open->firstWhere('professional_id', null),
            $open->whereNotNull('professional_id')->keyBy('professional_id')->all(),
        );
    }

    public static function businessDate(Unit $unit, ?CarbonImmutable $now = null): string
    {
        return ($now ?? CarbonImmutable::now())->setTimezone($unit->timezone)->toDateString();
    }

    public function unitClosed(): bool
    {
        return $this->unit !== null;
    }

    public function professionalClosed(string $professionalId): bool
    {
        return isset($this->professionals[$professionalId]);
    }

    /**
     * "Encerrada às 18:40 por Ana" para a tela.
     *
     * @return array{id: string, closed_time: string, label: string}|null
     */
    public static function describe(?QueueClosure $closure, Unit $unit): ?array
    {
        if ($closure === null) {
            return null;
        }
        $time = CarbonImmutable::instance($closure->closed_at)->setTimezone($unit->timezone)->format('H:i');
        $by = $closure->closer ? explode(' ', trim($closure->closer->name))[0] : null;

        return [
            'id' => $closure->id,
            'closed_time' => $time,
            'label' => 'Encerrada às '.$time.($by ? ' por '.$by : ''),
        ];
    }
}
