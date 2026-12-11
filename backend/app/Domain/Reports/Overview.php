<?php

namespace App\Domain\Reports;

use App\Models\Payment;
use App\Models\Professional;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Models\Visit;
use Carbon\CarbonImmutable;

/**
 * Visão geral para gráficos (1.36): faturamento, atendimentos, profissionais, serviços,
 * formas de pagamento e horários de chegada de uma unidade num período.
 * Faturamento = comandas pagas (valor recebido), pela data de movimento da comanda.
 */
final class Overview
{
    public const PERIODS = [7, 30, 90];

    private const WEEKDAYS = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    /** @return array<string, mixed> */
    public static function run(Unit $unit, int $days, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone($unit->timezone)->startOfDay();
        $from = $today->subDays($days - 1);
        $prevFrom = $from->subDays($days);

        $paid = fn (CarbonImmutable $a, CarbonImmutable $b) => Tab::query()->where('unit_id', $unit->id)->where('status', Tab::PAID)
            ->whereBetween('business_date', [$a->toDateString(), $b->toDateString()]);
        $done = fn (CarbonImmutable $a, CarbonImmutable $b) => Visit::query()->where('unit_id', $unit->id)->where('status', Visit::DONE)
            ->whereNotNull('finished_at')->where('finished_at', '>=', $a->utc())->where('finished_at', '<', $b->addDay()->utc());

        $tabs = $paid($from, $today)->get(['id', 'business_date', 'paid_total_cents']);
        $visits = $done($from, $today)->get(['professional_id', 'checked_in_at', 'finished_at']);
        $prevRevenue = (int) $paid($prevFrom, $from->subDay())->sum('paid_total_cents');
        $prevVisits = $done($prevFrom, $from->subDay())->count();

        $revenueByDay = [];
        foreach ($tabs as $t) {
            $d = $t->business_date->toDateString();
            $revenueByDay[$d] = ($revenueByDay[$d] ?? 0) + (int) $t->paid_total_cents;
        }
        $visitsByDay = [];
        $hours = array_fill(0, 24, 0);
        foreach ($visits as $v) {
            $d = CarbonImmutable::instance($v->finished_at ?? $v->checked_in_at)->setTimezone($unit->timezone)->toDateString();
            $visitsByDay[$d] = ($visitsByDay[$d] ?? 0) + 1;
            $hours[CarbonImmutable::instance($v->checked_in_at)->setTimezone($unit->timezone)->hour]++;
        }

        $daily = [];
        $weekdayRevenue = array_fill(0, 7, 0);
        $weekdayDays = array_fill(0, 7, 0);
        for ($d = $from; $d->lessThanOrEqualTo($today); $d = $d->addDay()) {
            $key = $d->toDateString();
            $daily[] = [
                'date' => $key,
                'label' => $d->format('d/m'),
                'weekday' => self::WEEKDAYS[$d->dayOfWeek],
                'revenue_cents' => $revenueByDay[$key] ?? 0,
                'visits' => $visitsByDay[$key] ?? 0,
            ];
            $weekdayRevenue[$d->dayOfWeek] += $revenueByDay[$key] ?? 0;
            $weekdayDays[$d->dayOfWeek]++;
        }

        $revenue = array_sum($revenueByDay);
        $count = $visits->count();
        $tabIds = $tabs->pluck('id')->all();

        $names = Professional::query()->whereIn('id', $visits->pluck('professional_id')->filter()->unique()->all())->pluck('display_name', 'id');
        $serviceByPro = TabItem::query()->whereIn('tab_id', $tabIds)->where('kind', TabItem::SERVICE)->where('courtesy', false)
            ->whereNotNull('professional_id')->groupBy('professional_id')
            ->selectRaw('professional_id, sum(price_cents * quantity - discount_cents) as cents')->pluck('cents', 'professional_id');
        $byProfessional = $visits->whereNotNull('professional_id')->groupBy('professional_id')
            ->map(fn ($rows, $id) => ['id' => (string) $id, 'name' => (string) ($names[$id] ?? 'Profissional'), 'visits' => $rows->count(), 'services_cents' => max(0, (int) ($serviceByPro[$id] ?? 0))])
            ->sortByDesc('visits')->values()->all();

        $topServices = TabItem::query()->whereIn('tab_id', $tabIds)->where('kind', TabItem::SERVICE)
            ->groupBy('name')->selectRaw('name, sum(quantity) as total, sum(case when courtesy then 0 else price_cents * quantity - discount_cents end) as cents')
            ->orderByDesc('total')->orderBy('name')->limit(6)->get()
            ->map(fn ($r) => ['name' => (string) $r->getAttribute('name'), 'count' => (int) $r->getAttribute('total'), 'cents' => max(0, (int) $r->getAttribute('cents'))])->all();

        $methods = Payment::query()->whereIn('tab_id', $tabIds)->whereNull('reversal_of')
            ->groupBy('method_name')->selectRaw('method_name, sum(amount_cents) as cents')->orderByDesc('cents')->get()
            ->map(fn ($r) => ['name' => (string) $r->getAttribute('method_name'), 'cents' => (int) $r->getAttribute('cents')])->all();

        $openHours = array_keys(array_filter($hours));
        $byHour = $openHours === [] ? [] : array_map(fn (int $h) => ['hour' => $h, 'label' => sprintf('%02dh', $h), 'arrivals' => $hours[$h]],
            range(min($openHours), max($openHours)));

        return [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'period' => ['days' => $days, 'from' => $from->toDateString(), 'to' => $today->toDateString(),
                'label' => $from->format('d/m').' a '.$today->format('d/m')],
            'totals' => [
                'revenue_cents' => $revenue,
                'visits' => $count,
                'average_ticket_cents' => $tabs->count() > 0 ? intdiv($revenue, $tabs->count()) : null,
                'paid_tabs' => $tabs->count(),
                'revenue_change_pct' => self::change($revenue, $prevRevenue),
                'visits_change_pct' => self::change($count, $prevVisits),
            ],
            'daily' => $daily,
            'by_weekday' => array_map(fn (int $i) => ['label' => self::WEEKDAYS[$i],
                'average_cents' => $weekdayDays[$i] > 0 ? intdiv($weekdayRevenue[$i], $weekdayDays[$i]) : 0], [1, 2, 3, 4, 5, 6, 0]),
            'by_professional' => $byProfessional,
            'top_services' => $topServices,
            'payment_methods' => $methods,
            'by_hour' => $byHour,
        ];
    }

    /** Variação percentual sobre o período anterior; null quando não havia base. */
    private static function change(int $current, int $previous): ?int
    {
        return $previous === 0 ? null : (int) round(($current - $previous) * 100 / $previous);
    }
}
