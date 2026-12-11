<?php

namespace App\Actions\Sites;

use App\Actions\Schedules\HoursView;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Models\UnitHour;
use App\Support\Contact\Phone;
use App\Support\Links;
use App\Support\Money;
use App\Support\Tenancy\Subdomain;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use App\Support\Time\MinuteOfDay;
use App\Support\Time\WeekIntervals;
use App\Support\UserPhoto;

/**
 * Página pública da barbearia (1.37, W1–W6). O modelo é o mesmo para todas; muda só a marca
 * (cor, logo e tema). Mostra o que já é público por natureza: unidades com endereço e horário,
 * serviços (preço se a barbearia quiser) e o nome de quem atende. Foto só de quem liberou para a TV.
 * Nada de clientes, agenda ou números da barbearia.
 */
final class PublicSite
{
    public function __construct(private readonly TenantContext $context) {}

    public function find(string $subdomain): Organization
    {
        $org = Subdomain::resolve(Subdomain::normalize($subdomain).'.'.config('tenancy.domain'));
        if ($org === null || ! $org->isActive() || ! $org->site_enabled || ! Tenancy::available($org)
            || in_array($org->db_status, ['provisioning', 'failed', 'suspended', 'closing'], true)) {
            throw new BusinessRuleException('site_not_found', 'Não achamos esta barbearia.', 404);
        }

        return $org;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inside(Organization $org, callable $callback): mixed
    {
        return Tenancy::run($org, fn () => $this->context->asOrganization($org, $callback));
    }

    /** @return array<string, mixed> */
    public function show(Organization $org): array
    {
        $branding = $org->branding();

        return $this->inside($org, function () use ($org, $branding) {
            $units = Unit::query()->where('status', 'active')->orderBy('name')->get();
            $services = Service::query()->where('status', 'active')->orderBy('price_cents')->orderBy('name')->get();
            $team = Professional::query()->with('membership.user')->where('status', 'active')->orderBy('display_name')->get();

            return [
                'subdomain' => $org->subdomain,
                // endereço próprio da página (H1): quem abriu por /b/<endereco> vai para ele
                'url' => Links::site($org, '/'),
                'name' => $branding['display_name'],
                'palette' => $branding['palette'],
                'theme' => $org->effectiveTheme(),
                'logo_url' => $org->logo_path === null ? null : "/api/v1/public/sites/{$org->subdomain}/logo?v=".$org->logo_updated_at?->getTimestamp(),
                'client_signup' => $org->site_client_signup,
                'units' => $units->map(fn (Unit $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'address' => implode(' · ', array_filter([$u->address_line, trim(implode(' - ', array_filter([$u->city, $u->state])))])) ?: null,
                    'phone' => $u->phone === null ? null : (str_starts_with($u->phone, '+55') ? Phone::format($u->phone) : $u->phone),
                    'whatsapp' => $u->phone !== null && str_starts_with($u->phone, '+55') && strlen($u->phone) === 14 ? ltrim($u->phone, '+') : null,
                    'status' => self::status($u),
                    'today' => (int) now($u->timezone)->dayOfWeek,
                    'maps_url' => $u->address_line === null ? null
                        : 'https://www.google.com/maps/search/?api=1&query='.rawurlencode(implode(', ', array_filter([$u->address_line, $u->city, $u->state]))),
                    'hours' => array_map(fn (array $d) => [
                        'label' => mb_strtoupper(mb_substr($d['label'], 0, 1)).mb_substr($d['label'], 1),
                        'text' => $d['intervals'] === [] ? 'Fechado' : implode(' e ', array_map(fn ($i) => "{$i['start']} às {$i['end']}", $d['intervals'])),
                    ], HoursView::forUnit($u)),
                ])->values()->all(),
                'price_from_label' => $org->site_show_prices && $services->isNotEmpty() ? Money::format((int) $services->min('price_cents')) : null,
                'services' => $services->map(fn (Service $s) => [
                    'name' => $s->name,
                    'description' => $s->description,
                    'duration_min' => $s->duration_min,
                    'price_label' => $org->site_show_prices ? Money::format($s->price_cents) : null,
                ])->values()->all(),
                'team' => $team->map(fn (Professional $p) => [
                    'name' => $p->display_name,
                    'photo_url' => UserPhoto::url($p->membership?->user, forTv: true),
                ])->values()->all(),
            ];
        });
    }

    /**
     * Aberto agora? Calculado no servidor, no fuso da unidade (W2).
     *
     * @return array{open: bool, label: string}
     */
    public static function status(Unit $unit): array
    {
        $now = now($unit->timezone);
        $minute = $now->hour * 60 + $now->minute;
        $rows = UnitHour::query()->where('unit_id', $unit->id)->orderBy('weekday')->orderBy('start_min')->get();
        foreach ($rows->where('weekday', $now->dayOfWeek) as $h) {
            if ($minute >= $h->start_min && $minute < $h->end_min) {
                return ['open' => true, 'label' => 'Aberto agora · fecha às '.MinuteOfDay::format($h->end_min)];
            }
        }
        for ($offset = 0; $offset <= 7; $offset++) {
            $day = ($now->dayOfWeek + $offset) % 7;
            $next = $rows->where('weekday', $day)->filter(fn (UnitHour $h) => $offset > 0 || $h->start_min > $minute)->first();
            if ($next !== null) {
                $when = match ($offset) {
                    0 => 'hoje',
                    1 => 'amanhã',
                    default => WeekIntervals::WEEKDAYS[$day],
                };

                return ['open' => false, 'label' => "Fechado · abre {$when} às ".MinuteOfDay::format($next->start_min)];
            }
        }

        return ['open' => false, 'label' => 'Fechado'];
    }
}
