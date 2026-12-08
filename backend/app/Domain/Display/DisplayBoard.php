<?php

namespace App\Domain\Display;

use App\Domain\Queue\QueueClosures;
use App\Models\Display;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * O que a TV mostra (regras T2 e T5 da 1.5). Só primeiro nome/inicial, cadeira e profissional:
 * nada de nome completo, telefone ou serviço.
 */
final class DisplayBoard
{
    /** @return array<string, mixed> */
    public static function build(Display $display): array
    {
        $unit = $display->unit;
        $now = CarbonImmutable::now();
        $dayStart = $now->setTimezone($unit->timezone)->startOfDay();

        $calls = Visit::query()->with(['client', 'appointment.client', 'professional', 'station'])
            ->where('unit_id', $unit->id)
            ->whereIn('status', [Visit::CALLED, Visit::IN_SERVICE, Visit::DONE])
            ->whereNotNull('called_at')->where('called_at', '>=', $dayStart)
            ->when($display->sectors, fn (Builder $q, array $sectors) => $q->where(fn (Builder $w) => $w
                ->whereNull('station_id')
                ->orWhereHas('station', fn (Builder $st) => $st->whereIn('sector', $sectors))))
            ->orderByDesc('called_at')->limit($display->history_count + 1)->get();

        $item = fn (Visit $v) => [
            'call_key' => $v->id.':'.$v->call_count,
            'name' => $v->publicName($unit->panel_name_format),
            'station' => $v->station?->name,
            'location' => $v->station ? $v->station->name.($v->station->sector ? ' · '.$v->station->sector : '') : null, // N8
            'second_call' => $v->missed_count > 0, // N6
            'status' => $v->status,
            'status_label' => match ($v->status) {
                Visit::CALLED => 'Chamando', Visit::IN_SERVICE => 'Em atendimento', default => 'Atendido'
            },
            'professional' => $display->show_professional || $display->layout === 'professionals' ? $v->professional?->display_name : null,
            'professional_id' => $display->layout === 'professionals' ? $v->professional_id : null,
            'time' => CarbonImmutable::instance($v->called_at)->setTimezone($unit->timezone)->format('H:i'),
        ];

        $first = $calls->first();
        $highlight = $first !== null && $first->status === Visit::CALLED
            && CarbonImmutable::instance($first->called_at)->diffInSeconds($now) < $display->highlight_sec;

        return [
            'display' => [
                'name' => $display->name, 'sound' => $display->sound, 'highlight_sec' => $display->highlight_sec,
                'show_professional' => $display->show_professional, 'layout' => $display->layout,
            ],
            'unit' => ['id' => $unit->id, 'name' => $unit->name, 'timezone' => $unit->timezone],
            'current' => $highlight ? $item($first) : null,
            'history' => $calls->slice($highlight ? 1 : 0, $display->history_count)->map($item)->values()->all(),
            'server_time' => $now->toIso8601String(),
        ] + ($display->layout === 'professionals' ? ProfessionalCards::build($unit, $calls, $now) : ['cards' => null, 'general_queue' => null, 'queue_closed' => QueueClosures::today($unit, $now)->unitClosed()]);
    }
}
