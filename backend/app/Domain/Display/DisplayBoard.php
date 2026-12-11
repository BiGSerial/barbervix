<?php

namespace App\Domain\Display;

use App\Domain\Queue\QueueClosures;
use App\Models\Display;
use App\Models\DisplayPromotion;
use App\Models\Visit;
use App\Support\UserPhoto;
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

        $showPro = $display->show_professional || $display->layout === 'professionals';
        // Na TV só a foto do profissional que permitiu (1.19b, P5).
        $proPhotos = $showPro ? UserPhoto::forProfessionals(array_values(array_unique(array_filter($calls->pluck('professional_id')->all()))), forTv: true) : [];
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
            'professional' => $showPro ? $v->professional?->display_name : null,
            'professional_initials' => $showPro && $v->professional ? self::initials($v->professional->display_name) : null,
            'professional_photo_url' => $showPro && $v->professional_id ? ($proPhotos[$v->professional_id] ?? null) : null,
            'client_initials' => $v->publicInitials($unit->panel_name_format),
            // 1.35 (CF4): caminho da foto só quando o cliente consentiu; a TV busca com o próprio token.
            'client_photo' => ($c = $v->photoClient()) ? '/tv/calls/'.$v->id.'/client-photo?v='.($c->photo_updated_at?->getTimestamp() ?? 0) : null,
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
            // 1.35: promoções alternadas quando não há chamada (sem dado pessoal).
            'promotions' => DisplayPromotion::query()->showingOn($unit, $now)->limit(DisplayPromotion::MAX_ACTIVE)->get()
                ->map(fn (DisplayPromotion $p) => [
                    'id' => $p->id, 'title' => $p->title, 'body' => $p->body, 'highlight' => $p->highlight,
                    'image' => $p->image_path !== null ? '/tv/promotions/'.$p->id.'/image?v='.($p->image_updated_at?->getTimestamp() ?? 0) : null,
                ])->values()->all(),
            'promotion_seconds' => DisplayPromotion::SLIDE_SECONDS,
        ] + ($display->layout === 'professionals' ? ProfessionalCards::build($unit, $calls, $now) : ['cards' => null, 'general_queue' => null, 'queue_closed' => QueueClosures::today($unit, $now)->unitClosed()]);
    }

    public static function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim((string) preg_replace('/[^\p{L}\s]/u', ' ', $name))) ?: []));
        $first = mb_substr($parts[0] ?? '?', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
