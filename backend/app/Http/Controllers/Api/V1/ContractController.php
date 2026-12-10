<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Contracts\ManageContracts;
use App\Domain\Access\Permission;
use App\Domain\Contracts\ContractKind;
use App\Http\Controllers\Controller;
use App\Models\Professional;
use App\Models\ProfessionalContract;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Vínculos e contratos dos profissionais (1.24c). Regras em App\Actions\Contracts\ManageContracts. */
final class ContractController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /** Panorama: vínculo vigente de cada profissional ativo e pendências de classificação. */
    public function overview(): JsonResponse
    {
        $this->authorize();
        $today = $this->today();
        $pros = Professional::query()->where('status', 'active')->orderBy('display_name')->get();
        $rows = $pros->map(function (Professional $p) use ($today) {
            $c = ProfessionalContract::at($p->id, $today);

            return [
                'professional' => ['id' => $p->id, 'name' => $p->display_name],
                'current' => $c === null ? null : $this->present($c, $today),
                'pending' => $c === null || $c->kind === ContractKind::Pending->value || ! $c->isRegular(),
            ];
        })->values();

        return response()->json(['data' => $rows, 'meta' => ['kinds' => ContractKind::options(), 'rent_periods' => ProfessionalContract::RENT_PERIODS,
            'pending_count' => $rows->where('pending', true)->count()]]);
    }

    public function index(string $professional): JsonResponse
    {
        $this->authorize();
        $pro = $this->professional($professional);
        $today = $this->today();

        return response()->json([
            'data' => ProfessionalContract::query()->where('professional_id', $pro->id)->orderByDesc('starts_on')->get()->map(fn ($c) => $this->present($c, $today))->values(),
            'meta' => ['kinds' => ContractKind::options(), 'rent_periods' => ProfessionalContract::RENT_PERIODS],
        ]);
    }

    public function store(Request $request, string $professional, ManageContracts $manage): JsonResponse
    {
        $this->authorize();
        $pro = $this->professional($professional);
        $data = $request->validate($this->rules(true), [], $this->names());
        $contract = $manage->create($pro, $data, $this->user($request));

        return response()->json(['data' => $this->present($contract, $contract->starts_on->toDateString())], 201);
    }

    public function update(Request $request, string $contract, ManageContracts $manage): JsonResponse
    {
        $this->authorize();
        $model = ProfessionalContract::query()->with('professional')->find($contract) ?? throw new NotFoundHttpException;
        $data = $request->validate($this->rules(false), [], $this->names());

        return response()->json(['data' => $this->present($manage->update($model, $data), $this->today())]);
    }

    public function end(Request $request, string $contract, ManageContracts $manage): JsonResponse
    {
        $this->authorize();
        $model = ProfessionalContract::query()->find($contract) ?? throw new NotFoundHttpException;
        $data = $request->validate(['ends_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:3', 'max:200']], [], ['ends_on' => 'fim', 'reason' => 'motivo']);

        return response()->json(['data' => $this->present($manage->end($model, (string) $data['ends_on'], (string) $data['reason'], $this->user($request)), $this->today())]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $creating): array
    {
        $money = ['sometimes', 'nullable', 'integer', 'between:0,100000000'];

        return [
            ...($creating ? [
                'kind' => ['required', Rule::in(array_column(ContractKind::options(), 'key'))],
                'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            ] : []),
            'fiscal_entity_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('fiscal_entities', 'id')->where('organization_id', $this->context->organizationId())],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'], 'signed_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'union_registered_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'salary_cents' => $money, 'chair_rent_cents' => $money,
            'chair_rent_period' => ['sometimes', 'nullable', Rule::in(array_keys(ProfessionalContract::RENT_PERIODS))],
            'notes' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return ['kind' => 'tipo de vínculo', 'starts_on' => 'início', 'ends_on' => 'fim', 'reference' => 'referência', 'union_registered_on' => 'homologação',
            'salary_cents' => 'salário', 'chair_rent_cents' => 'aluguel', 'notes' => 'observação'];
    }

    /** @return array<string, mixed> */
    private function present(ProfessionalContract $c, string $today): array
    {
        $kind = $c->kindEnum();
        $active = $c->starts_on->toDateString() <= $today && ($c->ends_on === null || $c->ends_on->toDateString() >= $today);

        return [
            'id' => $c->id, 'kind' => $c->kind, 'kind_label' => $kind->label(), 'share_label' => $kind->shareLabel(),
            'starts_on' => $c->starts_on->toDateString(), 'starts_label' => $c->starts_on->format('d/m/Y'),
            'ends_on' => $c->ends_on?->toDateString(), 'ends_label' => $c->ends_on?->format('d/m/Y'),
            'reference' => $c->reference, 'signed_on' => $c->signed_on?->toDateString(), 'union_registered_on' => $c->union_registered_on?->toDateString(),
            'salary_cents' => $c->salary_cents, 'salary_label' => $c->salary_cents !== null ? Money::format($c->salary_cents) : null,
            'chair_rent_cents' => $c->chair_rent_cents, 'chair_rent_label' => $c->chair_rent_cents !== null ? Money::format($c->chair_rent_cents).' '.(ProfessionalContract::RENT_PERIODS[$c->chair_rent_period ?? 'month'] ?? '') : null,
            'chair_rent_period' => $c->chair_rent_period, 'notes' => $c->notes, 'end_reason' => $c->end_reason,
            'active' => $active, 'regular' => $c->isRegular(),
            'warnings' => array_values(array_filter([
                $kind === ContractKind::Partner && ! $c->isRegular() ? 'Parceria sem homologação informada: a cota-parte segue como comissão no DRE até a regularização e a validação do contador.' : null,
                $kind === ContractKind::Pending ? 'Vínculo pendente: os valores do profissional entram como comissão até a classificação.' : null,
            ])),
            'allowed_actions' => $c->ends_on === null || $c->ends_on->toDateString() >= $today ? ['update', 'end'] : ['update'],
        ];
    }

    /** Hoje no fuso da organização (unidades compartilham o fuso no Brasil; a primeira manda). */
    private function today(): string
    {
        return CarbonImmutable::now()->setTimezone((string) (Unit::query()->orderBy('created_at')->value('timezone') ?? 'America/Sao_Paulo'))->toDateString();
    }

    private function professional(string $id): Professional
    {
        return Professional::query()->find($id) ?? throw new NotFoundHttpException;
    }

    private function authorize(): void
    {
        if (! $this->context->can(Permission::ContractsManage)) {
            throw new AuthorizationException;
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }
}
