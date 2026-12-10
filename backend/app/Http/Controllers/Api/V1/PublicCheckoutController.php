<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Checkout\ManageCheckout;
use App\Domain\Checkout\CheckoutProviders;
use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\CheckoutLink;
use App\Models\Organization;
use App\Models\PaymentTerminal;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Money;
use App\Support\QrSvg;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Autoatendimento do cliente (1.33d), sem login: o link é a credencial. Mostra só barbearia, unidade,
 * número da comanda, itens e total calculados no servidor. Nunca nome, telefone ou e-mail do cliente.
 * O e-mail do Pix (exigência da operadora) é repassado e não é guardado.
 */
final class PublicCheckoutController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(string $token, ManageCheckout $checkout): JsonResponse
    {
        [$link, $tab] = $this->resolve($token);
        $attempt = $this->attempt($tab);
        if ($attempt !== null && $attempt->isOpen()) {
            $attempt = $checkout->refresh($attempt);
        }

        return response()->json(['data' => $this->describe($link, $tab->refresh(), $attempt)]);
    }

    public function start(Request $request, string $token, ManageCheckout $checkout): JsonResponse
    {
        [$link, $tab] = $this->resolve($token, payable: true);
        $data = $request->validate(['channel' => ['required', Rule::in(array_keys(CheckoutAttempt::CHANNELS))], 'payer_email' => ['nullable', 'email:rfc', 'max:128']]);
        $attempt = $checkout->request($tab, $link->tab_version, $data['channel'], null, 'customer', $data['payer_email'] ?? null);

        return response()->json(['data' => $this->describe($link, $tab->refresh(), $attempt)], 201);
    }

    /** "Estou na maquininha": só então a ordem vai para o terminal reservado. */
    public function ready(string $token, ManageCheckout $checkout): JsonResponse
    {
        [$link, $tab] = $this->resolve($token);
        $attempt = $this->attempt($tab) ?? throw new BusinessRuleException('invalid_transition', 'Nenhuma cobrança em andamento.', 409);
        if ($attempt->origin !== 'customer') {
            throw new BusinessRuleException('invalid_transition', 'Esta cobrança é conduzida pela equipe.', 409);
        }

        return response()->json(['data' => $this->describe($link, $tab, $checkout->ready($attempt))]);
    }

    public function cancel(string $token, ManageCheckout $checkout): JsonResponse
    {
        [$link, $tab] = $this->resolve($token);
        $attempt = $this->attempt($tab) ?? throw new BusinessRuleException('invalid_transition', 'Nenhuma cobrança em andamento.', 409);
        if ($attempt->origin !== 'customer') {
            throw new BusinessRuleException('invalid_transition', 'Esta cobrança é conduzida pela equipe.', 409);
        }

        return response()->json(['data' => $this->describe($link, $tab, $checkout->cancel($attempt))]);
    }

    /** @return array{0: CheckoutLink, 1: Tab} */
    private function resolve(string $token, bool $payable = false): array
    {
        $invalid = new BusinessRuleException('invalid_link', 'Link inválido ou vencido. Peça um novo na recepção.', 404);
        if (! preg_match('/^[A-Za-z0-9]{43}$/', $token)) {
            throw $invalid;
        }
        $link = $this->context->withoutTenancy(fn () => CheckoutLink::query()->where('token_hash', hash('sha256', $token))->first());
        $organization = $link !== null ? $this->context->withoutTenancy(fn () => Organization::query()->find($link->organization_id)) : null;
        if ($link === null || $organization === null || $link->revoked_at !== null || $link->expires_at->lt(now()->subHour())) {
            throw $invalid;
        }
        $this->context->set($organization, null);
        $tab = Tab::query()->whereKey($link->tab_id)->firstOrFail();
        // depois de vencido o link ainda mostra o resultado por 1 h, mas não inicia cobrança
        if ($payable && (! $link->usable() || $tab->version !== $link->tab_version || $tab->status !== Tab::CLOSED)) {
            throw $invalid;
        }

        return [$link, $tab];
    }

    private function attempt(Tab $tab): ?CheckoutAttempt
    {
        return CheckoutAttempt::query()->where('tab_id', $tab->id)->latest()->first();
    }

    /** @return array<string, mixed> */
    private function describe(CheckoutLink $link, Tab $tab, ?CheckoutAttempt $a): array
    {
        $unit = Unit::query()->whereKey($tab->unit_id)->firstOrFail();
        $provider = app(CheckoutProviders::class)->current();
        $paid = $tab->status === Tab::PAID;
        $open = $a !== null && $a->isOpen();
        $terminal = $a?->terminal_id !== null ? PaymentTerminal::query()->whereKey($a->terminal_id)->first() : null;
        $ahead = $a !== null && $a->status === CheckoutAttempt::QUEUED && $a->terminal_id === null
            ? CheckoutAttempt::query()->where('unit_id', $a->unit_id)->where('status', CheckoutAttempt::QUEUED)->whereNull('terminal_id')->where('created_at', '<', $a->created_at)->count() : null;
        $usable = $link->usable() && $tab->version === $link->tab_version && $tab->status === Tab::CLOSED;

        return [
            'organization' => $this->context->organization()->name, 'unit' => $unit->name, 'tab_number' => $tab->number,
            'total_label' => Money::format($a !== null ? $a->amount_cents : TabTotals::of($tab)->total), 'paid' => $paid,
            'simulated' => $provider?->key() === 'simulator',
            'channels' => $usable && ! $open && $provider !== null ? collect($provider->channels())->map(fn ($c) => ['key' => $c, 'label' => CheckoutAttempt::CHANNELS[$c] ?? $c,
                'needs_email' => $c === 'pix' && $provider->key() !== 'simulator'])->values() : [],
            'attempt' => $a === null ? null : [
                'status' => $a->status, 'status_label' => CheckoutAttempt::LABELS[$a->status] ?? $a->status, 'channel' => $a->channel,
                'qr_data' => $open ? $a->qr_data : null, 'qr_svg' => $open ? QrSvg::dataUri($a->qr_data) : null, 'terminal' => $terminal?->label, 'queue_ahead' => $ahead,
                'reserved_until' => $a->status !== CheckoutAttempt::UNKNOWN && $a->external_id === null ? $terminal?->reserved_until?->toIso8601String() : null,
                'expires_at' => $a->expires_at->toIso8601String(),
                'allowed_actions' => $open && $a->origin === 'customer' ? array_values(array_filter([
                    $terminal !== null && $a->external_id === null && $a->status === CheckoutAttempt::QUEUED ? 'ready' : null, 'cancel'])) : [],
            ],
            'expires_at' => $link->expires_at->toIso8601String(),
        ];
    }
}
