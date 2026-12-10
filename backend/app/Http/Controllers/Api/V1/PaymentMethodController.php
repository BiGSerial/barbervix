<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cash\SavePaymentMethod;
use App\Domain\Access\Permission;
use App\Domain\Cash\PaymentMethodDefaults;
use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PaymentMethodController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(string $unit): JsonResponse
    {
        $this->authorizePermission(Permission::UnitsView);
        $model = $this->unit($unit);
        $manage = $this->context->can(Permission::UnitsManage);

        return response()->json([
            'data' => PaymentMethod::query()->where('unit_id', $model->id)->orderBy('position')->orderBy('name')->get()
                ->map(fn (PaymentMethod $m) => $this->present($m, $manage))->values(),
            'meta' => [
                'kinds' => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(PaymentMethodDefaults::KINDS), PaymentMethodDefaults::KINDS),
                'allowed_actions' => $manage ? ['create'] : [],
                'notice' => 'Pagamentos são apenas registrados pelo caixa. Não há integração com Pix, cartão ou banco.',
            ],
        ]);
    }

    public function store(Request $request, string $unit, SavePaymentMethod $save): JsonResponse
    {
        $this->authorizePermission(Permission::UnitsManage);
        /** @var array{name: string, kind: string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:30'],
            'kind' => ['required', Rule::in(['pix', 'debit', 'credit', 'other', 'cash'])],
        ]);

        return response()->json(['data' => $this->present($save($this->unit($unit), null, $data), true)], 201);
    }

    public function update(Request $request, string $unit, string $method, SavePaymentMethod $save): JsonResponse
    {
        $this->authorizePermission(Permission::UnitsManage);
        $model = $this->unit($unit);
        $target = PaymentMethod::query()->where('unit_id', $model->id)->find($method) ?? throw new NotFoundHttpException;
        /** @var array{name?: string, active?: bool, settle_days?: int, fee_bp?: int} $data */
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:30'], 'active' => ['sometimes', 'boolean'],
            'settle_days' => ['sometimes', 'integer'], 'fee_bp' => ['sometimes', 'integer']]);

        return response()->json(['data' => $this->present($save($model, $target, $data), true)]);
    }

    /** @return array<string, mixed> */
    private function present(PaymentMethod $m, bool $manage): array
    {
        return [
            'id' => $m->id, 'name' => $m->name, 'kind' => $m->kind, 'kind_label' => PaymentMethodDefaults::KINDS[$m->kind] ?? $m->kind,
            'active' => $m->active, 'settle_days' => $m->settle_days, 'fee_bp' => $m->fee_bp,
            'fee_label' => number_format($m->fee_bp / 100, 2, ',', '.').'%', 'defers_cash' => $m->defersCash(),
            'allowed_actions' => $manage ? ($m->kind === 'cash' ? ['rename'] : (in_array($m->kind, ['debit', 'credit'], true) ? ['rename', 'toggle', 'fees'] : ['rename', 'toggle'])) : [],
        ];
    }

    private function unit(string $id): Unit
    {
        return $this->context->accessibleUnit($id) ?? throw new NotFoundHttpException;
    }
}
