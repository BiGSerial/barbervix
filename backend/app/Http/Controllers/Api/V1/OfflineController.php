<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Offline\ManageOffline;
use App\Actions\Offline\SyncOfflineEvents;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\OfflineDevice;
use App\Models\OfflineEvent;
use App\Models\OfflinePin;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Contingência offline (1.9). Regras em ManageOffline e SyncOfflineEvents. */
final class OfflineController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(): JsonResponse
    {
        $this->authorizePermission(Permission::QueueManage);
        $manage = $this->context->can(Permission::OfflineManage);
        $units = Unit::query()->where('status', 'active')
            ->when($this->context->accessibleUnitIds() !== null, fn ($q) => $q->whereKey($this->context->accessibleUnitIds()))->orderBy('name')->get();
        $devices = OfflineDevice::query()->with(['unit', 'registrar'])->whereIn('unit_id', $units->pluck('id'))
            ->where(fn ($q) => $q->where('status', '!=', OfflineDevice::REVOKED)->orWhere('revoked_at', '>=', now()->subDays(30)))
            ->orderByDesc('created_at')->get();
        $review = $manage ? OfflineEvent::query()->with(['device', 'operator.user'])->whereIn('unit_id', $units->pluck('id'))->whereNull('resolved_at')
            ->where(fn ($q) => $q->where('status', OfflineEvent::REJECTED)->orWhere('flagged', true))->orderBy('received_at')->limit(200)->get() : collect();

        return response()->json(['data' => [
            'pin_set' => OfflinePin::query()->where('membership_id', $this->context->membership()->id)->exists(),
            'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'devices' => $devices->map(fn (OfflineDevice $d) => $this->device($d, $manage))->values(),
            'review' => $review->map(fn (OfflineEvent $e) => $this->event($e))->values(),
            'allowed_actions' => $manage ? ['register', 'review'] : [],
            'limits' => ['grant_hours' => ManageOffline::GRANT_HOURS, 'max_payment_label' => Money::format(ManageOffline::MAX_PAYMENT_CENTS)],
        ]]);
    }

    public function pin(Request $request, ManageOffline $offline): JsonResponse
    {
        $this->authorizePermission(Permission::QueueManage);
        $data = $request->validate(['pin' => ['required', 'string', 'regex:/^\d{4,6}$/']], ['pin.regex' => 'Use de 4 a 6 números.']);
        $offline->setPin($data['pin']);

        return response()->json(['data' => ['pin_set' => true]]);
    }

    public function register(Request $request, ManageOffline $offline): JsonResponse
    {
        $this->authorizePermission(Permission::OfflineManage);
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'min:2', 'max:60'], 'public_key' => ['required', 'string', 'max:400']]);
        $unit = $this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException;

        return response()->json(['data' => $this->device($offline->register($unit, $data['name'], $data['public_key'])->load(['unit', 'registrar']), true)], 201);
    }

    public function revoke(string $device, ManageOffline $offline): JsonResponse
    {
        $this->authorizePermission(Permission::OfflineManage);

        return response()->json(['data' => $this->device($offline->revoke($this->findDevice($device))->load(['unit', 'registrar']), true)]);
    }

    public function grant(Request $request, string $device, ManageOffline $offline): JsonResponse
    {
        $this->authorizePermission(Permission::QueueManage);
        $data = $request->validate(['device_time_ms' => ['required', 'integer', 'min:0']]);

        return response()->json(['data' => $offline->grant($this->findDevice($device), (int) $data['device_time_ms'])]);
    }

    public function sync(Request $request, string $device, SyncOfflineEvents $sync): JsonResponse
    {
        $this->authorizePermission(Permission::QueueManage);
        $data = $request->validate([
            'events' => ['present', 'array', 'max:200'],
            'events.*.body' => ['required', 'string', 'max:4000'],
            'events.*.hash' => ['required', 'string', 'size:64'],
            'events.*.signature' => ['required', 'string', 'max:200'],
        ]);
        $events = array_values(array_map(fn ($e) => ['body' => (string) $e['body'], 'hash' => (string) $e['hash'], 'signature' => (string) $e['signature']], $data['events']));

        return response()->json(['data' => $sync($this->findDevice($device), $events)]);
    }

    public function resolve(Request $request, string $event, ManageOffline $offline): JsonResponse
    {
        $this->authorizePermission(Permission::OfflineManage);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:200']], [], ['note' => 'nota']);
        $model = OfflineEvent::query()->with(['device', 'operator.user'])->find($event);
        if ($model === null || ! $this->context->canAccessUnit($model->device->unit)) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $this->event($offline->resolve($model, $data['note']))]);
    }

    private function findDevice(string $id): OfflineDevice
    {
        $device = OfflineDevice::query()->with('unit')->find($id);
        if ($device === null || ! $this->context->canAccessUnit($device->unit)) {
            throw new NotFoundHttpException;
        }

        return $device;
    }

    /** @return array<string, mixed> */
    private function device(OfflineDevice $d, bool $manage): array
    {
        $tz = $d->unit->timezone;

        return [
            'id' => $d->id, 'name' => $d->name, 'unit' => ['id' => $d->unit->id, 'name' => $d->unit->name],
            'status' => $d->status, 'status_label' => OfflineDevice::statusLabel($d->status),
            'registered_by' => $d->registrar?->name, 'registered_label' => CarbonImmutable::instance($d->created_at)->setTimezone($tz)->format('d/m/Y H:i'),
            'last_sync_label' => $d->last_sync_at ? CarbonImmutable::instance($d->last_sync_at)->setTimezone($tz)->format('d/m H:i') : null,
            'last_sequence' => $d->last_sequence,
            'allowed_actions' => $manage && $d->status !== OfflineDevice::REVOKED ? ['revoke'] : [],
        ];
    }

    /** @return array<string, mixed> */
    private function event(OfflineEvent $e): array
    {
        $tz = $e->device->unit->timezone ?? 'America/Sao_Paulo';
        $labels = ['walk_in' => 'Encaixe', 'check_in' => 'Check-in', 'call' => 'Chamada', 'transition' => 'Atendimento', 'add_item' => 'Serviço na comanda', 'pay' => 'Pagamento'];

        return [
            'id' => $e->id, 'seq' => $e->sequence, 'type' => $e->type, 'type_label' => $labels[$e->type] ?? $e->type,
            'device' => $e->device->name, 'operator' => $e->operator?->user->name,
            'status' => $e->status, 'status_label' => $e->status === OfflineEvent::APPLIED ? ($e->flagged ? 'Aplicado com alerta' : 'Aplicado') : 'Recusado',
            'flagged' => $e->flagged, 'code' => $e->error_code, 'message' => $e->message,
            'when_label' => $e->estimated_at ? CarbonImmutable::instance($e->estimated_at)->setTimezone($tz)->format('d/m H:i') : null,
            'received_label' => CarbonImmutable::instance($e->received_at)->setTimezone($tz)->format('d/m H:i'),
            'resolved' => $e->resolved_at !== null, 'resolution_note' => $e->resolution_note,
            'summary' => $this->summary($e),
        ];
    }

    private function summary(OfflineEvent $e): string
    {
        $p = $e->payload;

        return match ($e->type) {
            'walk_in' => 'Encaixe de '.mb_substr((string) ($p['name'] ?? ''), 0, 40),
            'pay' => 'Pagamento de '.Money::format((int) array_sum(array_column((array) ($p['parts'] ?? []), 'amount_cents'))),
            'transition' => ['start' => 'Iniciar', 'finish' => 'Finalizar', 'missed' => 'Ausente', 'left' => 'Desistiu', 'recall' => 'Chamar de novo'][$p['action'] ?? ''] ?? 'Mudança',
            default => $e->type,
        };
    }
}
