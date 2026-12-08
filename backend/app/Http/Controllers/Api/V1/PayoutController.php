<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Commission\ManageCommissionRule;
use App\Actions\Commission\ManagePayout;
use App\Actions\Commission\SignPayout;
use App\Domain\Access\Permission;
use App\Domain\Commission\Earnings;
use App\Domain\Commission\PayoutAccess;
use App\Domain\Commission\PayoutDocument;
use App\Domain\Commission\PayoutPdf;
use App\Http\Controllers\Controller;
use App\Models\CommissionPayout;
use App\Models\Professional;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Acertos de comissão, recibo assinado e "Meus ganhos" (1.14). */
class PayoutController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly PayoutAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['sometimes', 'nullable', 'uuid'], 'professional_id' => ['sometimes', 'nullable', 'uuid'], 'status' => ['sometimes', 'nullable', Rule::in([CommissionPayout::PENDING, CommissionPayout::SIGNED, CommissionPayout::DISPUTED, CommissionPayout::CANCELLED])]]);
        $all = $this->context->can(Permission::CommissionsManage) || $this->context->can(Permission::CommissionsView);
        $own = $this->access->ownProfessionalId();
        if (! $all && ($own === null || ! $this->context->can(Permission::CommissionsOwn))) {
            throw new AuthorizationException;
        }
        $units = $this->context->accessibleUnitIds();
        $rows = CommissionPayout::query()->with(['unit', 'professional'])
            ->when(! $all, fn ($q) => $q->where('professional_id', $own))
            ->when($all && $units !== null, fn ($q) => $q->whereIn('unit_id', $units))
            ->when($all && ! empty($data['professional_id']), fn ($q) => $q->where('professional_id', $data['professional_id']))
            ->when(! empty($data['unit_id']), fn ($q) => $q->where('unit_id', $data['unit_id']))
            ->when(! empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderByDesc('number')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (CommissionPayout $p) => $this->row($p))->values(), 'meta' => ['can_create' => $this->access->canManage()]]);
    }

    public function preview(Request $request, ManagePayout $manage): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'], 'professional_id' => ['required', 'uuid'], 'until' => ['required', 'date_format:Y-m-d'],
            'lines' => ['sometimes', 'array', 'max:10'], 'lines.*.kind' => ['required', Rule::in(['advance', 'bonus'])],
            'lines.*.amount_cents' => ['required', 'integer', 'between:1,10000000'],
        ]);
        [$unit, $professional] = $this->target($data);

        return response()->json(['data' => $manage->preview($unit, $professional, (string) $data['until'], array_values((array) ($data['lines'] ?? [])))]);
    }

    public function store(Request $request, ManagePayout $manage): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'], 'professional_id' => ['required', 'uuid'], 'until' => ['required', 'date_format:Y-m-d'],
            'expected_count' => ['sometimes', 'integer', 'min:0'],
            'method' => ['required', Rule::in(array_keys(CommissionPayout::METHODS))], 'paid_on' => ['required', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'lines' => ['sometimes', 'array', 'max:10'],
            'lines.*.kind' => ['required', Rule::in(['advance', 'bonus'])],
            'lines.*.description' => ['required', 'string', 'min:3', 'max:120'],
            'lines.*.amount_cents' => ['required', 'integer', 'between:1,10000000'],
        ]);
        [$unit, $professional] = $this->target($data);
        $payout = $manage->create($unit, $professional, $data, $this->user($request));

        return response()->json(['data' => $this->detail($payout->load(['unit', 'professional', 'lines']))], 201);
    }

    public function show(string $payout): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->find($payout))]);
    }

    public function cancel(Request $request, string $payout, ManagePayout $manage): JsonResponse
    {
        $model = $this->find($payout);
        if (! $this->access->canManage($model->unit_id)) {
            throw new AuthorizationException;
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $manage->cancel($model, trim((string) $data['reason']), $this->user($request));

        return response()->json(['data' => $this->detail($this->find($payout))]);
    }

    public function sign(Request $request, string $payout, SignPayout $sign): JsonResponse
    {
        $model = $this->ownOrFail($payout);
        $data = $request->validate([
            'password' => ['required', 'string', 'max:200'], 'signature' => ['required', 'string', 'max:300000'], 'accepted' => ['required', 'accepted'],
        ]);
        $sign->sign($model, $this->user($request), (string) $data['password'], (string) $data['signature'], (string) $request->ip(), $request->userAgent());

        return response()->json(['data' => $this->detail($this->find($payout))]);
    }

    public function dispute(Request $request, string $payout, SignPayout $sign): JsonResponse
    {
        $model = $this->ownOrFail($payout);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);
        $sign->dispute($model, $this->user($request), trim((string) $data['reason']));

        return response()->json(['data' => $this->detail($this->find($payout))]);
    }

    public function pdf(string $payout): Response
    {
        $model = $this->find($payout);

        return response(PayoutPdf::render($model), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="recibo-'.$model->code().'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function earnings(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $own = $this->access->ownProfessionalId();
        if (! $this->context->can(Permission::CommissionsOwn) || $own === null) {
            return response()->json(['data' => null, 'meta' => ['notice' => 'Seu acesso não está vinculado a um profissional. Peça à gerência para vincular.']]);
        }
        $month = $data['month'] ?? substr(ManageCommissionRule::today(null), 0, 7);
        $summary = Earnings::month($own, (string) $month);
        $payouts = $summary['payouts'];
        unset($summary['payouts'], $summary['payout_ids']);

        return response()->json(['data' => $summary + ['payouts' => $payouts->map(fn (CommissionPayout $p) => $this->row($p))->values()]]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Unit, 1: Professional}
     */
    private function target(array $data): array
    {
        if (! $this->access->canManage((string) $data['unit_id'])) {
            throw new AuthorizationException;
        }
        $unit = Unit::query()->whereKey((string) $data['unit_id'])->first() ?? throw new NotFoundHttpException;
        $professional = Professional::query()->whereKey((string) $data['professional_id'])->first() ?? throw new NotFoundHttpException;

        return [$unit, $professional];
    }

    private function find(string $id): CommissionPayout
    {
        $payout = CommissionPayout::query()->with(['unit', 'professional', 'lines'])->whereKey($id)->first();
        if ($payout === null || ! $this->access->canSee($payout)) {
            throw new NotFoundHttpException; // não revela que o recibo existe (R14)
        }

        return $payout;
    }

    private function ownOrFail(string $id): CommissionPayout
    {
        $payout = $this->find($id);
        if (! $this->access->isOwn($payout)) {
            throw new AuthorizationException('Só o profissional do recibo pode assinar ou contestar.');
        }

        return $payout;
    }

    /** @return array<string, mixed> */
    private function row(CommissionPayout $p): array
    {
        $tz = $p->unit->timezone;

        return [
            'id' => $p->id, 'code' => $p->code(),
            'professional' => ['id' => $p->professional_id, 'name' => $p->professional->display_name],
            'unit' => ['id' => $p->unit_id, 'name' => $p->unit->name],
            'period_label' => $p->period_from->format('d/m/Y').' a '.$p->period_to->format('d/m/Y'),
            'net_cents' => $p->net_cents, 'net_label' => Money::format($p->net_cents),
            'method_label' => CommissionPayout::METHODS[$p->method] ?? $p->method, 'paid_on_label' => $p->paid_on->format('d/m/Y'),
            'status' => $p->status, 'status_label' => CommissionPayout::statusLabel($p->status),
            'issued_label' => CarbonImmutable::instance($p->issued_at)->setTimezone($tz)->format('d/m/Y H:i'),
            'signed_label' => $p->signed_at ? CarbonImmutable::instance($p->signed_at)->setTimezone($tz)->format('d/m/Y H:i') : null,
            'allowed_actions' => $this->access->actions($p),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(CommissionPayout $p): array
    {
        return $this->row($p) + [
            'document' => $p->document,
            'document_hash' => $p->document_hash,
            'intact' => PayoutDocument::intact($p),
            'declaration' => PayoutDocument::declaration($p->net_cents),
            'verification_code' => $p->verificationCode(),
            'signer_name' => $p->signer_name,
            'dispute_reason' => $p->dispute_reason,
            'cancel_reason' => $p->cancel_reason,
        ];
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
