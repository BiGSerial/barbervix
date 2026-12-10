<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Checkout\ManageCheckout;
use App\Domain\Cash\CashAccess;
use App\Domain\Checkout\SimulatedCheckoutProvider;
use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\PaymentMethod;
use App\Models\Tab;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Cobrança externa (1.33a). Nesta versão só o SIMULADOR, fora de produção. */
final class CheckoutController extends Controller
{
    public const SIMULATOR_NOTICE = 'SIMULADOR — nenhuma operadora é chamada, nenhum valor é cobrado. Serve só para testar o fluxo.';

    public function __construct(private readonly TenantContext $context, private readonly CashAccess $access) {}

    public function show(string $tab, ManageCheckout $checkout): JsonResponse
    {
        $model = $this->tab($tab);
        $current = CheckoutAttempt::query()->where('tab_id', $model->id)->latest()->first();
        if ($current !== null && $current->status === CheckoutAttempt::PENDING && SimulatedCheckoutProvider::enabled()) {
            $current = $checkout->refresh($current);
        }
        $methods = PaymentMethod::query()->where('unit_id', $model->unit_id)->where('active', true)->orderBy('position')->get();

        return response()->json(['data' => [
            'available' => SimulatedCheckoutProvider::enabled(), 'provider' => 'simulator', 'notice' => self::SIMULATOR_NOTICE,
            'channels' => collect(CheckoutAttempt::CHANNELS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label,
                'methods' => $methods->filter(fn (PaymentMethod $m) => in_array($m->kind, CheckoutAttempt::CHANNEL_KINDS[$key], true))
                    ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name])->values()])->values(),
            'attempt' => $current !== null ? $this->present($current) : null,
        ]]);
    }

    public function store(Request $request, string $tab, ManageCheckout $checkout): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'channel' => ['required', Rule::in(array_keys(CheckoutAttempt::CHANNELS))], 'method_id' => ['required', 'uuid']]);
        $attempt = $checkout->request($this->tab($tab), (int) $data['version'], $data['channel'], $data['method_id']);

        return response()->json(['data' => $this->present($attempt)], 201);
    }

    public function refresh(string $attempt, ManageCheckout $checkout): JsonResponse
    {
        return response()->json(['data' => $this->present($checkout->refresh($this->attempt($attempt)))]);
    }

    public function cancel(string $attempt, ManageCheckout $checkout): JsonResponse
    {
        return response()->json(['data' => $this->present($checkout->cancel($this->attempt($attempt)))]);
    }

    /** Só no simulador: faz o papel do cliente no terminal. Não marca nada como pago; a baixa vem da consulta. */
    public function simulate(Request $request, string $attempt, SimulatedCheckoutProvider $sim): JsonResponse
    {
        if (! SimulatedCheckoutProvider::enabled()) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate(['outcome' => ['required', Rule::in(['approve', 'reject'])]]);
        $a = $this->attempt($attempt);
        if ($a->provider !== 'simulator' || $a->external_id === null) {
            throw new NotFoundHttpException;
        }
        $sim->simulate($a->external_id, $data['outcome']);

        return response()->json(['data' => ['simulated' => true]]);
    }

    private function tab(string $id): Tab
    {
        $tab = Tab::query()->whereKey($id)->first();
        if ($tab === null || $this->context->accessibleUnit($tab->unit_id) === null || ! $this->access->canOperate($tab->unit)) {
            throw new NotFoundHttpException;
        }

        return $tab;
    }

    private function attempt(string $id): CheckoutAttempt
    {
        $a = CheckoutAttempt::query()->whereKey($id)->first();
        if ($a === null) {
            throw new NotFoundHttpException;
        }
        $this->tab($a->tab_id);

        return $a;
    }

    /** @return array<string, mixed> */
    private function present(CheckoutAttempt $a): array
    {
        return [
            'id' => $a->id, 'status' => $a->status, 'status_label' => CheckoutAttempt::LABELS[$a->status] ?? $a->status, 'channel' => $a->channel,
            'channel_label' => CheckoutAttempt::CHANNELS[$a->channel] ?? $a->channel, 'amount_label' => Money::format($a->amount_cents),
            'provider' => $a->provider, 'simulated' => $a->provider === 'simulator', 'external_id' => $a->external_id, 'reason' => $a->exception_reason,
            'expires_at' => $a->expires_at->toIso8601String(),
            'allowed_actions' => $a->status === CheckoutAttempt::PENDING ? array_merge(['refresh', 'cancel'], $a->provider === 'simulator' ? ['simulate'] : []) : [],
        ];
    }
}
