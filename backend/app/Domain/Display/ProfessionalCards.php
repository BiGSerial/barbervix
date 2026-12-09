<?php

namespace App\Domain\Display;

use App\Domain\Agenda\Availability;
use App\Domain\Agenda\ProfessionalDay;
use App\Domain\Queue\QueueClosures;
use App\Domain\Queue\QueuePlanner;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\UserPhoto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Cards dos profissionais na TV (1.11, T10–T12): situação de cada um e quantos esperam por ele.
 * Só o nome de exibição do profissional, horários e números: nenhum nome de quem espera.
 */
final class ProfessionalCards
{
    public const LABELS = [
        'calling' => 'Chamando', 'in_service' => 'Em atendimento', 'break' => 'Em pausa',
        'away' => 'Fora do horário', 'available' => 'Disponível',
    ];

    /**
     * @param  Collection<int, Visit>  $calls  chamadas visíveis nesta tela (mais recente primeiro)
     * @return array{cards: list<array<string, mixed>>, general_queue: int, queue_closed: bool}
     */
    public static function build(Unit $unit, Collection $calls, CarbonImmutable $now): array
    {
        $tz = $unit->timezone;
        $dayStart = $now->setTimezone($tz)->startOfDay();
        $minute = ProfessionalDay::minute($dayStart, $now);
        $hm = fn (int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        $today = Visit::query()->where('unit_id', $unit->id)->where('checked_in_at', '>=', $dayStart)
            ->whereIn('status', [Visit::WAITING, Visit::CALLED, Visit::IN_SERVICE])
            ->get(['id', 'status', 'professional_id', 'preferred_professional_id', 'called_at', 'started_at']);
        $waiting = $today->where('status', Visit::WAITING);
        // Fila de cada um pelo plano (1.18): sem preferência conta para quem vai atender.
        $plan = QueuePlanner::build($unit, null, null, $now);
        $general = count(array_filter($plan->entries, fn ($e) => $e['kind'] === 'unassigned'));

        $cards = [];
        $pros = Availability::professionalsOf($unit);
        // Na TV só a foto de quem permitiu (1.19b, P5).
        $photos = UserPhoto::forProfessionals(array_map(fn ($p) => $p->id, $pros), forTv: true);
        foreach ($pros as $pro) {
            $queue = $plan->professionals[$pro->id]['count'] ?? 0;
            $called = $today->where('status', Visit::CALLED)->where('professional_id', $pro->id)->sortByDesc('called_at')->first();
            $serving = $today->where('status', Visit::IN_SERVICE)->where('professional_id', $pro->id)->sortByDesc('started_at')->first();
            $day = ProfessionalDay::load($pro, $unit, $dayStart);
            if ($day->work === [] && $called === null && $serving === null && $queue === 0) {
                continue; // folga sem ninguém esperando (T10)
            }
            $inside = fn (array $ranges) => collect($ranges)->first(fn ($r) => $r[0] <= $minute && $minute < $r[1]);
            $detail = null;
            if ($called !== null) {
                $status = 'calling';
                $call = $calls->firstWhere('id', $called->id);
                $detail = $call ? $call->publicName($unit->panel_name_format) : null;
            } elseif ($serving !== null) {
                $status = 'in_service';
                $detail = $serving->started_at ? 'desde '.CarbonImmutable::instance($serving->started_at)->setTimezone($tz)->format('H:i') : null;
            } elseif (($pause = $inside($day->breaks) ?? $inside(array_map(fn ($b) => [$b[0], $b[1]], $day->blocks))) !== null) {
                $status = 'break';
                $detail = $pause[1] < 1440 ? 'volta às '.$hm($pause[1]) : null;
            } elseif ($inside($day->work) === null) {
                $status = 'away';
                $next = collect($day->work)->filter(fn ($r) => $r[0] > $minute)->min(fn ($r) => $r[0]);
                $detail = $next !== null ? 'chega às '.$hm((int) $next) : ($day->work !== [] ? 'encerrou o dia' : 'folga hoje');
            } else {
                $status = 'available';
            }
            $cards[] = [
                'id' => $pro->id, 'name' => $pro->display_name, 'initials' => self::initials($pro->display_name),
                'photo_url' => $photos[$pro->id] ?? null,
                'status' => $status, 'status_label' => self::LABELS[$status], 'detail' => $detail, 'queue' => $queue,
            ];
        }

        return ['cards' => $cards, 'general_queue' => $general, 'queue_closed' => QueueClosures::today($unit, $now)->unitClosed()];
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) preg_replace('/[^\p{L}\s]/u', ' ', $name))) ?: [];
        $parts = array_values(array_filter($parts));
        $first = mb_substr($parts[0] ?? '?', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
