<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Commission\ManageConsumption;
use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Domain\Agenda\Availability;
use App\Domain\Products\ProductSearch;
use App\Http\Controllers\Controller;
use App\Models\ProfessionalConsumption;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Consumo do profissional (1.15, K1–K7 e K16). */
class ConsumptionController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly AgendaAccess $agenda) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'professional_id' => ['sometimes', 'nullable', 'uuid'],
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        // Sem unidade: todas as unidades acessíveis (ex.: Meus ganhos do profissional).
        $unit = empty($data['unit_id']) ? null : $this->unit((string) $data['unit_id']);
        $ids = $this->context->accessibleUnitIds(); // null = todas
        $units = Unit::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')->get();
        $all = $this->seesAll();
        $own = $this->agenda->ownProfessionalId();
        if (! $all && $own === null) {
            throw new AuthorizationException;
        }
        $today = CarbonImmutable::now()->setTimezone(($unit ?? $units->first())->timezone ?? 'America/Sao_Paulo');
        $from = $data['from'] ?? $today->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        $rows = ProfessionalConsumption::query()->with(['professional', 'author', 'unit'])->whereIn('unit_id', $unit ? [$unit->id] : $units->modelKeys())
            ->whereBetween('business_date', [$from, $to])
            ->when(! $all, fn ($q) => $q->where('professional_id', $own))
            ->when($all && ! empty($data['professional_id']), fn ($q) => $q->where('professional_id', $data['professional_id']))
            ->orderByDesc('consumed_at')->limit(300)->get();
        $active = $rows->where('status', '!=', ProfessionalConsumption::CANCELLED);

        return response()->json([
            'data' => $rows->map(fn (ProfessionalConsumption $c) => $this->row($c, $c->unit))->values(),
            'meta' => [
                'from' => $from, 'to' => $to,
                'open_label' => Money::format((int) $active->where('status', ProfessionalConsumption::OPEN)->sum('total_cents')),
                'total_label' => Money::format((int) $active->sum('total_cents')),
                'can_create_for_others' => $unit !== null && $this->canManage($unit),
                'own_professional_id' => $own,
                'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
                'professionals' => $unit !== null && $this->canManage($unit)
                    ? array_map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name], Availability::professionalsOf($unit)) : [],
            ],
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'q' => ['sometimes', 'nullable', 'string', 'max:80'], 'code' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $unit = $this->unit((string) $data['unit_id']);
        if (! $this->canManage($unit) && $this->agenda->ownProfessionalId() === null) {
            throw new AuthorizationException;
        }
        // 1.20b: qualquer produto ativo pode ser retirado; o produto diz se é cobrado (R1).
        $result = ProductSearch::run($unit->id, ['q' => $data['q'] ?? null, 'code' => $data['code'] ?? null, 'status' => 'active'], false);

        return response()->json(['data' => $result['items'], 'meta' => ['exact_id' => $result['exact']]]);
    }

    public function store(Request $request, ManageConsumption $manage): JsonResponse
    {
        $data = $request->validate([
            'id' => ['sometimes', 'nullable', 'uuid'], 'unit_id' => ['required', 'uuid'], 'professional_id' => ['sometimes', 'nullable', 'uuid'],
            'product_id' => ['required', 'uuid'], 'quantity' => ['required', 'integer', 'between:1,10'],
        ]);
        $unit = $this->unit((string) $data['unit_id']);
        $own = $this->agenda->ownProfessionalId();
        $professionalId = (string) ($data['professional_id'] ?? $own ?? '');
        // K1: o próprio profissional para si; tabs.manage para qualquer um da unidade.
        if ($professionalId === '' || (! $this->canManage($unit) && $professionalId !== $own)) {
            throw new AuthorizationException('Você só pode lançar o seu próprio consumo.');
        }
        $consumption = $manage->create($unit, $professionalId, $data, $this->user($request));

        return response()->json(['data' => $this->row($consumption->load(['professional', 'author']), $unit)], $consumption->wasRecentlyCreated ? 201 : 200);
    }

    public function cancel(Request $request, string $consumption, ManageConsumption $manage): JsonResponse
    {
        $model = ProfessionalConsumption::query()->with('unit')->whereKey($consumption)->first() ?? throw new NotFoundHttpException;
        if (! $this->canManage($model->unit)) {
            throw new AuthorizationException('Peça à recepção ou à gerência para cancelar.');
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $done = $manage->cancel($model, trim((string) $data['reason']), $this->user($request));

        return response()->json(['data' => $this->row($done->load(['professional', 'author']), $model->unit)]);
    }

    /** @return array<string, mixed> */
    private function row(ProfessionalConsumption $c, Unit $unit): array
    {
        return [
            'id' => $c->id, 'professional' => ['id' => $c->professional_id, 'name' => $c->professional->display_name],
            'product' => $c->product_name, 'quantity' => $c->quantity,
            'unit_price_label' => Money::format($c->unit_price_cents), 'total_cents' => $c->total_cents, 'total_label' => Money::format($c->total_cents),
            'staff_price' => $c->charged && $c->unit_price_cents !== $c->regular_price_cents,
            'charged' => $c->charged, 'charged_label' => $c->charged ? null : 'Material da barbearia',
            'at_label' => CarbonImmutable::instance($c->consumed_at)->setTimezone($unit->timezone)->format('d/m/Y H:i'),
            'by' => $c->author?->name,
            // Material da barbearia não entra no acerto: fica "Registrada", sem valor (1.20b, R4).
            'status' => $c->status, 'status_label' => ! $c->charged && $c->status === ProfessionalConsumption::OPEN ? 'Registrada' : ProfessionalConsumption::statusLabel($c->status),
            'cancel_reason' => $c->cancel_reason,
            'allowed_actions' => $c->status === ProfessionalConsumption::OPEN && $this->canManage($unit) ? ['cancel'] : [],
        ];
    }

    private function canManage(Unit $unit): bool
    {
        return $this->context->can(Permission::TabsManage) && $this->context->canAccessUnit($unit);
    }

    private function seesAll(): bool
    {
        return $this->context->can(Permission::TabsManage) || $this->context->can(Permission::CommissionsView);
    }

    private function unit(string $id): Unit
    {
        $unit = Unit::query()->whereKey($id)->first();
        if ($unit === null || ! $this->context->canAccessUnit($unit)) {
            throw new NotFoundHttpException;
        }

        return $unit;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
