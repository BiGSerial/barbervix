<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Checkout\ManageCheckout;
use App\Actions\Checkout\ManageCheckoutLink;
use App\Domain\Cash\CashAccess;
use App\Domain\Checkout\CheckoutProviders;
use App\Domain\Checkout\SimulatedCheckoutProvider;
use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\PaymentMethod;
use App\Models\PaymentTerminal;
use App\Models\Tab;
use App\Support\Links;
use App\Support\Money;
use App\Support\QrSvg;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cobrança externa (1.33): simulador fora de produção, ou a conta Mercado Pago do estabelecimento
 * (Point, QR dinâmico e Pix). A baixa só acontece depois da consulta autenticada à operadora.
 */
final class CheckoutController extends Controller
{
    public const SIMULATOR_NOTICE = 'SIMULADOR — nenhuma operadora é chamada, nenhum valor é cobrado. Serve só para testar o fluxo.';

    public const PROVIDER_NOTICE = 'O valor vai direto para a conta Mercado Pago da barbearia. O BarberVix só pede a cobrança e confere o resultado.';

    public function __construct(private readonly TenantContext $context, private readonly CashAccess $access, private readonly CheckoutProviders $providers) {}

    public function show(string $tab, ManageCheckout $checkout): JsonResponse
    {
        $model = $this->tab($tab);
        $current = CheckoutAttempt::query()->where('tab_id', $model->id)->latest()->first();
        if ($current !== null && $current->isOpen()) {
            $current = $checkout->refresh($current);
        }
        $provider = $this->providers->current();
        $channels = $provider?->channels() ?? [];
        $methods = PaymentMethod::query()->where('unit_id', $model->unit_id)->where('active', true)->orderBy('position')->get();
        $simulated = $provider?->key() === 'simulator';

        return response()->json(['data' => [
            'available' => $provider !== null, 'provider' => $provider?->key(), 'environment' => $provider?->environment(),
            'notice' => $provider === null ? null : ($simulated ? self::SIMULATOR_NOTICE : self::PROVIDER_NOTICE),
            'channels' => collect(CheckoutAttempt::CHANNELS)->only($channels)->map(fn ($label, $key) => ['key' => $key, 'label' => $label,
                'needs_email' => $key === 'pix' && ! $simulated,
                'methods' => $methods->filter(fn (PaymentMethod $m) => in_array($m->kind, CheckoutAttempt::CHANNEL_KINDS[$key], true))
                    ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name])->values()])->values(),
            'attempt' => $current !== null ? $this->present($current) : null,
        ]]);
    }

    public function store(Request $request, string $tab, ManageCheckout $checkout): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'channel' => ['required', Rule::in(array_keys(CheckoutAttempt::CHANNELS))],
            'method_id' => ['required', 'uuid'], 'payer_email' => ['nullable', 'email:rfc', 'max:128']]);
        $attempt = $checkout->request($this->tab($tab), (int) $data['version'], $data['channel'], $data['method_id'], 'staff', $data['payer_email'] ?? null);

        return response()->json(['data' => $this->present($attempt)], 201);
    }

    /** Link do autoatendimento: o token aparece só nesta resposta (QR na tela do balcão). */
    public function link(Request $request, string $tab, ManageCheckoutLink $links): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer']]);
        $created = $links->create($this->tab($tab), (int) $data['version']);

        $url = Links::site($this->context->organization(), '/pagar/'.$created['token']); // H5

        return response()->json(['data' => ['token' => $created['token'], 'url' => $url, 'qr_svg' => QrSvg::dataUri($url),
            'expires_at' => $created['link']->expires_at->toIso8601String()]], 201);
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
        $open = $a->isOpen();
        $terminal = $a->terminal_id !== null ? PaymentTerminal::query()->whereKey($a->terminal_id)->first() : null;

        return [
            'id' => $a->id, 'status' => $a->status, 'status_label' => CheckoutAttempt::LABELS[$a->status] ?? $a->status, 'channel' => $a->channel,
            'channel_label' => CheckoutAttempt::CHANNELS[$a->channel] ?? $a->channel, 'amount_label' => Money::format($a->amount_cents),
            'provider' => $a->provider, 'simulated' => $a->provider === 'simulator', 'external_id' => $a->external_id, 'reason' => $a->exception_reason,
            'origin' => $a->origin, 'terminal' => $terminal?->label, 'qr_data' => $open ? $a->qr_data : null,
            'qr_svg' => $open ? QrSvg::dataUri($a->qr_data) : null,
            'expires_at' => $a->expires_at->toIso8601String(),
            'allowed_actions' => $open ? array_merge(['refresh', 'cancel'], $a->provider === 'simulator' && $a->status === CheckoutAttempt::PENDING ? ['simulate'] : []) : [],
        ];
    }
}
