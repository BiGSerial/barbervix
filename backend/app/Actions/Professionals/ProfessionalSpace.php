<?php

namespace App\Actions\Professionals;

use App\Audit\AuditLogger;
use App\Models\Professional;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Visit;
use App\Support\UserPhoto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Espaço do profissional (1.36): "Meu dia" e "Meu perfil".
 * Só números do próprio profissional; nada de colegas nem de clientes além dos dele.
 */
final class ProfessionalSpace
{
    /** Dias do gráfico da semana. */
    public const WEEK_DAYS = 7;

    /** Janela dos serviços mais feitos. */
    public const TOP_DAYS = 30;

    private const WEEKDAYS = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> */
    public function day(Professional $professional, Unit $unit, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone($unit->timezone)->startOfDay();
        $weekStart = $today->subDays(self::WEEK_DAYS - 1);

        $visits = Visit::query()->where('professional_id', $professional->id)->where('unit_id', $unit->id)
            ->where('status', Visit::DONE)->whereNotNull('finished_at')
            ->where('finished_at', '>=', $weekStart->utc())
            ->get(['started_at', 'finished_at']);
        $values = $this->serviceValues($professional, $unit, $weekStart->toDateString(), $today->toDateString());

        $week = [];
        for ($d = $weekStart; $d->lessThanOrEqualTo($today); $d = $d->addDay()) {
            $date = $d->toDateString();
            $week[] = [
                'date' => $date,
                'label' => $d->isSameDay($today) ? 'Hoje' : self::WEEKDAYS[$d->dayOfWeek],
                'done' => $visits->filter(fn (Visit $v) => $v->finished_at !== null && CarbonImmutable::instance($v->finished_at)->setTimezone($unit->timezone)->toDateString() === $date)->count(),
                'services_cents' => $values[$date] ?? 0,
            ];
        }
        $todayVisits = $visits->filter(fn (Visit $v) => $v->finished_at !== null && CarbonImmutable::instance($v->finished_at)->greaterThanOrEqualTo($today));
        $minutes = $todayVisits->sum(fn (Visit $v) => $v->started_at && $v->finished_at
            ? max(0, (int) round(CarbonImmutable::instance($v->started_at)->diffInMinutes(CarbonImmutable::instance($v->finished_at)))) : 0);
        $done = $todayVisits->count();

        return [
            'unit' => ['id' => $unit->id, 'name' => $unit->name],
            'today' => [
                'done' => $done,
                'service_minutes' => $minutes,
                'average_minutes' => $done > 0 ? (int) round($minutes / $done) : null,
                'services_cents' => $values[$today->toDateString()] ?? 0,
            ],
            'week' => $week,
            'week_total' => ['done' => array_sum(array_column($week, 'done')), 'services_cents' => array_sum(array_column($week, 'services_cents'))],
            'top_services' => $this->topServices($professional, $today->subDays(self::TOP_DAYS - 1)->toDateString(), $today->toDateString()),
        ];
    }

    /** @return array<string, mixed> */
    public function profile(Professional $professional, User $user, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $professional->loadMissing(['units', 'services']);
        $tz = $professional->units->first()->timezone ?? 'America/Sao_Paulo';
        $monthStart = $now->setTimezone($tz)->startOfMonth();

        $done = Visit::query()->where('professional_id', $professional->id)->where('status', Visit::DONE);
        $returning = DB::table('visits')->where('organization_id', $professional->organization_id)
            ->where('professional_id', $professional->id)->where('status', Visit::DONE)->whereNotNull('client_id')
            ->groupBy('client_id')->havingRaw('count(*) > 1')->select('client_id');

        return [
            'id' => $professional->id,
            'display_name' => $professional->display_name,
            'name' => $user->name,
            'photo_url' => UserPhoto::url($user),
            'photo_visibility' => $user->photo_visibility,
            'headline' => $professional->headline,
            'bio' => $professional->bio,
            'since_label' => 'Na equipe desde '.self::monthLabel(CarbonImmutable::instance($professional->created_at)->setTimezone($tz)),
            'units' => $professional->units->where('status', Unit::STATUS_ACTIVE)->sortBy('name')->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'services' => $professional->services->where('status', 'active')->sortBy('name')->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->name, 'price_cents' => $s->price_cents,
                'duration_min' => (int) ($s->getRelation('pivot')->getAttribute('duration_min') ?? $s->duration_min),
            ])->values(),
            'numbers' => [
                'total_done' => (clone $done)->count(),
                'month_done' => (clone $done)->where('finished_at', '>=', $monthStart->utc())->count(),
                'clients' => (clone $done)->whereNotNull('client_id')->distinct()->count('client_id'),
                'returning_clients' => DB::query()->fromSub($returning, 'r')->count(),
            ],
            'top_services' => $this->topServices($professional, $now->setTimezone($tz)->subDays(89)->toDateString(), $now->setTimezone($tz)->toDateString()),
        ];
    }

    /** @param  array{headline?: string|null, bio?: string|null}  $data */
    public function saveAbout(Professional $professional, array $data, ?string $unitId): Professional
    {
        return DB::transaction(function () use ($professional, $data, $unitId) {
            $clean = fn (?string $v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '')) === '' ? null : $v;
            $changes = [];
            foreach (['headline', 'bio'] as $field) {
                if (array_key_exists($field, $data) && $clean($data[$field]) !== $professional->{$field}) {
                    $changes[$field] = $clean($data[$field]);
                }
            }
            if ($changes !== []) {
                $professional->forceFill($changes)->save();
                // Só quais campos mudaram: o texto é do profissional e não vai para o histórico.
                $this->audit->record('professional.about_updated', $professional, null, ['fields' => array_keys($changes)], $unitId);
            }

            return $professional;
        });
    }

    /**
     * Valor de tabela dos serviços feitos por ele, por dia, nas comandas fechadas ou pagas (sem cortesias).
     *
     * @return array<string, int>
     */
    private function serviceValues(Professional $professional, Unit $unit, string $from, string $to): array
    {
        return TabItem::query()->join('tabs', 'tabs.id', '=', 'tab_items.tab_id')
            ->where('tabs.organization_id', $professional->organization_id)
            ->where('tab_items.professional_id', $professional->id)->where('tab_items.kind', TabItem::SERVICE)->where('tab_items.courtesy', false)
            ->where('tabs.unit_id', $unit->id)->whereIn('tabs.status', [Tab::CLOSED, Tab::PAID])
            ->whereBetween('tabs.business_date', [$from, $to])
            ->groupBy('tabs.business_date')
            ->selectRaw('tabs.business_date as day, sum(tab_items.price_cents * tab_items.quantity - tab_items.discount_cents) as cents')
            ->get()
            ->mapWithKeys(fn ($r) => [CarbonImmutable::parse((string) $r->getAttribute('day'))->toDateString() => max(0, (int) $r->getAttribute('cents'))])
            ->all();
    }

    /** @return list<array{name: string, count: int}> */
    private function topServices(Professional $professional, string $from, string $to): array
    {
        return array_values(TabItem::query()->join('tabs', 'tabs.id', '=', 'tab_items.tab_id')
            ->where('tabs.organization_id', $professional->organization_id)
            ->where('tab_items.professional_id', $professional->id)->where('tab_items.kind', TabItem::SERVICE)
            ->whereIn('tabs.status', [Tab::CLOSED, Tab::PAID])->whereBetween('tabs.business_date', [$from, $to])
            ->groupBy('tab_items.name')->selectRaw('tab_items.name as name, sum(tab_items.quantity) as total')
            ->orderByDesc('total')->orderBy('tab_items.name')->limit(5)->get()
            ->map(fn ($r) => ['name' => (string) $r->getAttribute('name'), 'count' => (int) $r->getAttribute('total')])->all());
    }

    private static function monthLabel(CarbonImmutable $date): string
    {
        $months = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

        return $months[$date->month - 1].' de '.$date->year;
    }
}
