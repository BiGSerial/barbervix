<?php

namespace App\Actions\Offline;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Agenda\Availability;
use App\Domain\Offline\EcdsaSignature;
use App\Domain\Offline\OfflinePinHasher;
use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\Membership;
use App\Models\OfflineDevice;
use App\Models\OfflineEvent;
use App\Models\OfflineGrant;
use App\Models\OfflinePin;
use App\Models\PaymentMethod;
use App\Models\Service;
use App\Models\Tab;
use App\Models\Unit;
use App\Models\Visit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Aparelho, PIN, autorização e revisão da contingência offline (1.9, O1–O5, O12). */
final class ManageOffline
{
    public const GRANT_HOURS = 8;

    public const MAX_PAYMENT_CENTS = 50_000;

    public const OPERATIONS = ['walk_in', 'check_in', 'call', 'transition', 'add_item'];

    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function register(Unit $unit, string $name, string $spkiBase64): OfflineDevice
    {
        $pem = EcdsaSignature::pemFromSpki($spkiBase64)
            ?? throw new BusinessRuleException('invalid_key', 'Chave do aparelho inválida. Use um navegador atualizado.', 422, ['public_key' => ['Chave inválida.']]);

        return DB::transaction(function () use ($unit, $name, $pem) {
            $current = OfflineDevice::query()->where('unit_id', $unit->id)->where('status', OfflineDevice::ACTIVE)->lockForUpdate()->get();
            foreach ($current as $old) {
                $this->revokeLocked($old, 'Substituído por novo aparelho');
            }
            $device = OfflineDevice::create(['unit_id' => $unit->id, 'name' => $name, 'public_key' => $pem, 'registered_by' => auth()->id()]);
            $this->audit->record('offline.device_registered', $device, null, ['name' => $name], $unit->id);

            return $device;
        });
    }

    public function revoke(OfflineDevice $device): OfflineDevice
    {
        return DB::transaction(function () use ($device) {
            $locked = OfflineDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === OfflineDevice::REVOKED) {
                return $locked;
            }
            $this->revokeLocked($locked, null);

            return $locked;
        });
    }

    public function setPin(string $pin): void
    {
        if (OfflinePinHasher::isWeak($pin)) {
            throw new BusinessRuleException('weak_pin', 'PIN fácil demais. Evite números repetidos ou em sequência.', 422, ['pin' => ['PIN fraco.']]);
        }
        $membership = $this->context->membership();
        DB::transaction(function () use ($membership, $pin) {
            OfflinePin::query()->updateOrCreate(['membership_id' => $membership->id], OfflinePinHasher::make($pin));
            $this->audit->record('offline.pin_set', $membership, null, ['pin' => 'definido'], null);
        });
    }

    /**
     * Emite a autorização e a fotografia do dia (O2–O4, O14).
     *
     * @return array<string, mixed>
     */
    public function grant(OfflineDevice $device, int $deviceTimeMs): array
    {
        if ($device->status !== OfflineDevice::ACTIVE) {
            throw new BusinessRuleException('device_revoked', 'Este aparelho não está mais ativo para contingência.', 409);
        }
        $unit = $device->unit;
        $now = CarbonImmutable::now();
        $skew = $deviceTimeMs - (int) $now->getTimestampMs();
        if (abs($skew) > 86_400_000) {
            throw new BusinessRuleException('clock_invalid', 'O relógio do aparelho está muito errado. Ajuste a data e a hora.', 422);
        }
        $services = $this->services($unit);
        $operators = $this->operators($unit);

        return DB::transaction(function () use ($device, $unit, $now, $skew, $services, $operators) {
            $grant = OfflineGrant::create([
                'device_id' => $device->id, 'issued_at' => $now, 'expires_at' => $now->addHours(self::GRANT_HOURS), 'skew_ms' => $skew,
                'max_payment_cents' => self::MAX_PAYMENT_CENTS, 'price_version' => hash('sha256', (string) json_encode($services)),
                'operators' => collect($operators)->mapWithKeys(fn ($o) => [$o['membership_id'] => $o['operations']])->all(),
                'issued_by' => auth()->id(),
            ]);
            $this->audit->record('offline.grant_issued', $device, null, ['operators' => count($operators), 'expires' => $grant->expires_at->setTimezone($unit->timezone)->format('d/m H:i')], $unit->id);

            return [
                'grant' => [
                    'id' => $grant->id, 'device_id' => $device->id, 'issued_at' => $grant->issued_at->toIso8601String(),
                    'expires_at' => $grant->expires_at->toIso8601String(), 'expires_label' => $grant->expires_at->setTimezone($unit->timezone)->format('d/m H:i'),
                    'skew_ms' => $skew, 'max_payment_cents' => $grant->max_payment_cents, 'price_version' => $grant->price_version,
                ],
                'device' => ['id' => $device->id, 'name' => $device->name, 'last_sequence' => $device->last_sequence, 'last_hash' => $device->last_hash],
                'organization' => ['id' => $this->context->organizationId(), 'name' => $this->context->organization()->publicName()],
                'unit' => ['id' => $unit->id, 'name' => $unit->name, 'timezone' => $unit->timezone],
                'business_date' => $now->setTimezone($unit->timezone)->toDateString(),
                'operators' => $operators,
                'snapshot' => $this->snapshot($unit, $services),
            ];
        });
    }

    public function resolve(OfflineEvent $event, string $note): OfflineEvent
    {
        if ($event->resolved_at !== null) {
            return $event;
        }

        return DB::transaction(function () use ($event, $note) {
            $event->forceFill(['resolved_by' => auth()->id(), 'resolved_at' => now(), 'resolution_note' => $note])->save();
            $this->audit->record('offline.review_resolved', $event, null, ['note' => $note, 'code' => $event->error_code], $event->unit_id);

            return $event;
        });
    }

    public static function hasPendingReview(string $unitId): bool
    {
        return OfflineEvent::query()->where('unit_id', $unitId)->whereNull('resolved_at')
            ->where(fn ($q) => $q->where('status', OfflineEvent::REJECTED)->orWhere('flagged', true))->exists();
    }

    private function revokeLocked(OfflineDevice $device, ?string $reason): void
    {
        $device->forceFill(['status' => OfflineDevice::REVOKED, 'revoked_at' => now()])->save();
        $this->audit->record('offline.device_revoked', $device, null, array_filter(['name' => $device->name, 'reason' => $reason]), $device->unit_id);
    }

    /** @return list<array{membership_id: string, name: string, salt: string, hash: string, iterations: int, operations: list<string>}> */
    private function operators(Unit $unit): array
    {
        $pins = OfflinePin::query()->get()->keyBy('membership_id');
        $members = Membership::query()->with(['user', 'role', 'units'])->whereIn('id', $pins->keys())->get();
        $result = [];
        foreach ($members as $m) {
            if (! $m->hasPermission(Permission::QueueManage) || ! $m->canAccessUnit($unit)) {
                continue;
            }
            $pin = $pins[$m->id];
            $result[] = [
                'membership_id' => $m->id, 'name' => $m->user->name, 'salt' => $pin->salt, 'hash' => $pin->hash, 'iterations' => $pin->iterations,
                'operations' => $m->hasPermission(Permission::CashOperate) ? [...self::OPERATIONS, 'pay'] : self::OPERATIONS,
            ];
        }
        usort($result, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $result;
    }

    /** @return list<array{id: string, name: string, price_cents: int}> */
    private function services(Unit $unit): array
    {
        return array_values(Service::query()->where('status', 'active')
            ->join('service_unit', 'service_unit.service_id', '=', 'services.id')->where('service_unit.unit_id', $unit->id)
            ->orderBy('services.name')->get(['services.id', 'services.name', 'services.price_cents', 'service_unit.price_cents as unit_price'])
            ->map(fn ($s) => ['id' => (string) $s->id, 'name' => (string) $s->name, 'price_cents' => $s->getAttribute('unit_price') === null ? (int) $s->price_cents : (int) $s->getAttribute('unit_price')])
            ->all());
    }

    /**
     * Só o necessário do dia, sem telefone nem e-mail (O14).
     *
     * @param  list<array{id: string, name: string, price_cents: int}>  $services
     * @return array<string, mixed>
     */
    private function snapshot(Unit $unit, array $services): array
    {
        $tz = $unit->timezone;
        $start = CarbonImmutable::now($tz)->startOfDay()->utc();
        $end = $start->addDay();
        $visits = Visit::query()->with(['client', 'appointment.client', 'tab.items'])->where('unit_id', $unit->id)
            ->where(fn ($q) => $q->whereIn('status', [Visit::WAITING, Visit::CALLED, Visit::IN_SERVICE])
                ->orWhereHas('tab', fn ($t) => $t->whereIn('status', [Tab::OPEN, Tab::CLOSED])))
            ->where('checked_in_at', '>=', $start->subDay())->orderBy('checked_in_at')->get();
        $appointments = Appointment::query()->with('client')->where('unit_id', $unit->id)->where('status', Appointment::SCHEDULED)
            ->whereBetween('starts_at', [$start, $end])->whereDoesntHave('visit')->orderBy('starts_at')->get();

        return [
            'services' => $services,
            'professionals' => array_map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name], Availability::professionalsOf($unit)),
            'payment_methods' => PaymentMethod::query()->where('unit_id', $unit->id)->where('active', true)->orderBy('position')->get(['id', 'name', 'kind'])->toArray(),
            'visits' => $visits->map(fn (Visit $v) => [
                'id' => $v->id, 'name' => $v->personName(), 'status' => $v->status, 'professional_id' => $v->professional_id,
                'preferred_professional_id' => $v->preferred_professional_id, 'checked_in_at' => $v->checked_in_at->toIso8601String(),
                'appointment_time' => $v->appointment ? CarbonImmutable::instance($v->appointment->starts_at)->setTimezone($tz)->format('H:i') : null,
                'tab' => $v->tab ? [
                    'status' => $v->tab->status, 'label' => '#'.$v->tab->number, 'total_cents' => TabTotals::of($v->tab)->total,
                    'items' => $v->tab->items->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'quantity' => $i->quantity, 'price_cents' => $i->price_cents])->values()->all(),
                ] : null,
            ])->values()->all(),
            'appointments' => $appointments->map(fn (Appointment $a) => [
                'id' => $a->id, 'name' => $a->client->name, 'time' => CarbonImmutable::instance($a->starts_at)->setTimezone($tz)->format('H:i'),
                'professional_id' => $a->professional_id,
            ])->values()->all(),
        ];
    }
}
