<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Platform\DeleteOrganization;
use App\Actions\Platform\ManageOrganizations;
use App\Domain\Billing\BillingStatus;
use App\Domain\Organizations\Features;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\Subdomain;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Painel Vixforge (S3): só o registro central de cada barbearia, nunca os dados dela.
 * Situação, rótulos e ações possíveis vêm daqui; a interface só desenha.
 */
final class PlatformOrganizationController extends Controller
{
    public function __construct(private readonly ManageOrganizations $manage) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'situation' => ['nullable', Rule::in(['active', 'suspended', 'provisioning', 'failed', 'overdue', 'deleting', 'closed'])],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        $orgs = Organization::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('subdomain', 'ilike', '%'.addcslashes(strtolower($q), '%_\\').'%')))
            // 1.39: excluídas só no filtro delas
            ->when(($data['situation'] ?? null) !== 'closed', fn ($query) => $query->whereNull('closed_at'))
            ->when($data['situation'] ?? null, fn ($query, $s) => match ($s) {
                'closed' => $query->whereNotNull('closed_at'),
                'deleting' => $query->whereNotNull('deletion_scheduled_for'),
                'active' => $query->where('status', Organization::STATUS_ACTIVE)->whereIn('db_status', ['ready', 'shared']),
                'suspended' => $query->where('status', Organization::STATUS_SUSPENDED),
                // 1.38: com cobrança vencida em aberto
                'overdue' => $query->whereIn('id', Invoice::query()->where('status', Invoice::OPEN)->where('due_on', '<', BillingStatus::today()->toDateString())->select('organization_id')),
                default => $query->where('db_status', $s),
            })
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(50);
        $members = Tenancy::centralDb()->table('organization_user')->whereIn('organization_id', $orgs->pluck('id'))
            ->where('status', Membership::STATUS_ACTIVE)->selectRaw('organization_id, count(*) as total')->groupBy('organization_id')
            ->pluck('total', 'organization_id');

        return response()->json([
            'data' => $orgs->getCollection()->map(fn (Organization $o) => $this->row($o, (int) ($members[$o->id] ?? 0)))->values(),
            'meta' => ['total' => $orgs->total(), 'domain' => config('tenancy.domain'), 'databases' => Tenancy::enabled(),
                'summary' => PlatformBillingController::summary()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_email' => ['required', 'string', 'email:rfc', 'max:254'],
            'subdomain' => ['required', 'string', 'max:40'],
            'demo' => ['sometimes', 'boolean'],
        ]);
        $result = $this->manage->create($this->actor($request), trim($data['name']), trim($data['owner_name']), $data['owner_email'], $data['subdomain'], (bool) ($data['demo'] ?? false));

        return response()->json(['data' => [
            ...$this->row($result['organization'], Tenancy::centralDb()->table('organization_user')->where('organization_id', $result['organization']->id)->count()),
            // P2: o dono recebe por e-mail o link para criar a senha; nenhuma senha aparece aqui
            'owner_account' => $result['owner_account'],
        ]], 201);
    }

    public function resendWelcome(Request $request, string $organization): JsonResponse
    {
        $org = Organization::query()->findOrFail($organization);
        $this->manage->resendWelcome($this->actor($request), $org);

        return response()->json(['data' => ['message' => 'Enviamos um novo link para o e-mail do dono.']]);
    }

    public function update(Request $request, string $organization): JsonResponse
    {
        $data = $request->validate([
            'subdomain' => ['sometimes', 'string', 'max:40'],
            'unit_limit' => ['sometimes', 'nullable', 'integer', 'between:1,500'],
            'features' => ['sometimes', 'array'],
            'features.*' => ['boolean'],
        ]);
        $org = $this->manage->update($this->actor($request), $this->find($organization), $data);

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    public function suspend(Request $request, string $organization): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $org = $this->manage->suspend($this->actor($request), $this->find($organization), trim($data['reason']));

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    public function reactivate(Request $request, string $organization): JsonResponse
    {
        $org = $this->manage->reactivate($this->actor($request), $this->find($organization));

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    public function retry(Request $request, string $organization): JsonResponse
    {
        $org = $this->manage->retryProvision($this->actor($request), $this->find($organization));

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    public function restoreDemo(Request $request, string $organization): JsonResponse
    {
        $org = $this->manage->restoreDemo($this->actor($request), $this->find($organization));

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    /** 1.39 (X1–X3): agenda a exclusão definitiva (7 dias para cancelar). */
    public function scheduleDeletion(Request $request, string $organization, DeleteOrganization $delete): JsonResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string', 'max:120']]);
        $org = $delete->schedule($this->actor($request), $this->find($organization), $data['confirmation']);

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    public function cancelDeletion(Request $request, string $organization, DeleteOrganization $delete): JsonResponse
    {
        $org = $delete->cancel($this->actor($request), $this->find($organization));

        return response()->json(['data' => $this->row($org, $this->membersOf($org))]);
    }

    /** Endereço livre? Para a tela avisar enquanto digita (quem decide é o cadastro). */
    public function checkSubdomain(Request $request): JsonResponse
    {
        $data = $request->validate(['subdomain' => ['required', 'string', 'max:40'], 'organization_id' => ['nullable', 'uuid']]);
        $except = isset($data['organization_id']) ? Organization::query()->whereKey($data['organization_id'])->first() : null;
        $problem = Subdomain::problem($data['subdomain'], $except);

        return response()->json(['data' => ['available' => $problem === null, 'message' => $problem,
            'address' => Subdomain::normalize($data['subdomain']).'.'.config('tenancy.domain')]]);
    }

    /** @return array<string, mixed> */
    private function row(Organization $o, int $members): array
    {
        $situation = match (true) {
            $o->closed_at !== null => ['closed', 'Excluída em '.$o->closed_at->timezone('America/Sao_Paulo')->format('d/m/Y'), 'neutral'],
            $o->deletion_scheduled_for !== null => ['deleting', 'Exclusão em '.$o->deletion_scheduled_for->timezone('America/Sao_Paulo')->format('d/m/Y H:i'), 'danger'],
            $o->db_status === 'failed' => ['failed', 'Falhou ao criar o banco', 'danger'],
            $o->db_status === 'provisioning' => ['provisioning', 'Criando banco', 'warn'],
            $o->status === Organization::STATUS_SUSPENDED => ['suspended', 'Suspensa', 'danger'],
            default => ['active', 'Ativa', 'success'],
        };
        $unitsHint = null;
        if ($o->unit_limit !== null && ! in_array($o->db_status, ['provisioning', 'failed', 'closed'], true)) {
            $count = Tenancy::run($o, fn () => app(TenantContext::class)->withoutTenancy(
                fn () => Unit::query()->where('organization_id', $o->id)->count()));
            $unitsHint = $count > $o->unit_limit ? "Já tem {$count} unidades, acima do limite: nenhuma nova poderá ser criada." : null;
        }

        return [
            'id' => $o->id,
            'name' => $o->name,
            'subdomain' => $o->subdomain,
            'address' => $o->subdomain === null ? null : $o->subdomain.'.'.config('tenancy.domain'),
            'situation' => $situation[0],
            'situation_label' => $situation[1],
            'situation_tone' => $situation[2],
            'suspension_reason' => $o->suspension_reason,
            'suspended_at' => $o->suspended_at?->toIso8601String(),
            'database' => match ($o->db_status) {
                'shared' => 'Banco compartilhado (modo de desenvolvimento)',
                'ready' => 'Banco próprio',
                'provisioning' => 'Criando o banco…',
                'failed' => 'Falhou: '.($o->provision_error ?? 'motivo não registrado'),
                default => $o->db_status,
            },
            'provisioned_at' => $o->provisioned_at?->toIso8601String(),
            'created_at' => $o->created_at?->toIso8601String(),
            'members' => $members,
            'demo' => $o->demo,
            'demo_restored_at' => $o->demo_restored_at?->toIso8601String(),
            'unit_limit' => $o->unit_limit,
            'unit_limit_warning' => $unitsHint,
            ...PlatformBillingController::listInfo($o), // 1.38: plano e situação de pagamento
            'features' => array_map(fn (string $key) => [
                'key' => $key, 'label' => self::featureLabel($key), 'enabled' => Features::enabled($o, $key),
            ], array_keys(Features::DEFAULTS)),
            // 1.39: exclusão definitiva
            'deletion' => [
                'scheduled_for' => $o->deletion_scheduled_for?->toIso8601String(),
                'closed_at' => $o->closed_at?->toIso8601String(),
                'confirmation_word' => $o->closed_at === null ? DeleteOrganization::confirmationWord($o) : null,
                'grace_days' => DeleteOrganization::GRACE_DAYS,
            ],
            'allowed_actions' => $o->closed_at !== null ? [] : array_values(array_filter([
                'edit',
                $o->status === Organization::STATUS_SUSPENDED && $o->deletion_scheduled_for === null ? 'schedule_deletion' : null,
                $o->deletion_scheduled_for !== null ? 'cancel_deletion' : null,
                $o->status === Organization::STATUS_ACTIVE && $situation[0] === 'active' ? 'suspend' : null,
                $o->status === Organization::STATUS_SUSPENDED && $o->deletion_scheduled_for === null ? 'reactivate' : null,
                $o->db_status === 'failed' ? 'retry_provision' : null,
                $o->demo && $situation[0] === 'active' ? 'restore_demo' : null,
            ])),
        ];
    }

    private static function featureLabel(string $key): string
    {
        return match ($key) {
            Features::CUSTOMIZATION => 'Personalização (temas e cores)',
            default => $key,
        };
    }

    private function membersOf(Organization $o): int
    {
        return Tenancy::centralDb()->table('organization_user')->where('organization_id', $o->id)->where('status', Membership::STATUS_ACTIVE)->count();
    }

    private function find(string $id): Organization
    {
        return Organization::query()->whereKey($id)->firstOrFail();
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
