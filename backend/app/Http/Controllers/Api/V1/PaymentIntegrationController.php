<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Checkout\ManagePaymentAccount;
use App\Domain\Access\Permission;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\PaymentProviderAccount;
use App\Models\PaymentTerminal;
use App\Models\PaymentUnitBinding;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Integração com a operadora (1.33b): conta do estabelecimento, maquininhas e caixas por unidade.
 * Só quem tem checkout.integrations. Tokens nunca saem do servidor.
 */
final class PaymentIntegrationController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(): JsonResponse
    {
        $this->authorizeIntegrations();
        $account = PaymentProviderAccount::query()->where('provider', ManagePaymentAccount::PROVIDER)->where('environment', ManagePaymentAccount::environment())
            ->where('status', '<>', 'revoked')->first();
        $units = collect($this->context->accessibleUnitIds() ?? Unit::query()->pluck('id')->all());
        $terminals = $account !== null ? PaymentTerminal::query()->where('account_id', $account->id)->orderBy('label')->get() : collect();
        $bindings = PaymentUnitBinding::query()->whereIn('unit_id', $units)->get()->keyBy('unit_id');
        $enabled = ManagePaymentAccount::enabled();

        return response()->json(['data' => [
            'provider' => 'mercadopago', 'enabled' => $enabled, 'environment' => ManagePaymentAccount::environment(),
            'channels' => array_keys(array_filter((array) config('checkout.mercadopago.channels'))),
            'notice' => 'O dinheiro vai direto para a conta Mercado Pago da barbearia. O BarberVix não recebe, não guarda e não repassa valores, e não cobra taxa por venda.',
            'account' => $account === null ? null : [
                'id' => $account->id, 'status' => $account->status, 'external_user_id' => $account->external_user_id, 'live_mode' => $account->live_mode,
                'expires_at' => $account->expires_at?->toIso8601String(), 'last_error' => $account->last_error,
            ],
            'terminals' => $terminals->map(fn (PaymentTerminal $t) => ['id' => $t->id, 'label' => $t->label, 'external_id' => $t->external_id, 'unit_id' => $t->unit_id,
                'status' => $t->status, 'status_label' => PaymentTerminal::LABELS[$t->status] ?? $t->status, 'operating_mode' => $t->operating_mode])->values(),
            'units' => Unit::query()->whereIn('id', $units)->orderBy('name')->get()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name,
                'pos' => $bindings[$u->id]->external_pos_id ?? null])->values(),
            'allowed_actions' => ! $enabled ? [] : ($account === null || $account->status !== PaymentProviderAccount::ACTIVE
                ? ['connect'] : ['disconnect', 'sync_terminals', 'bind_terminal', 'bind_unit']),
        ]]);
    }

    public function connect(ManagePaymentAccount $accounts): JsonResponse
    {
        $this->authorizeIntegrations();

        return response()->json(['data' => ['authorization_url' => $accounts->start()]]);
    }

    /** A página de retorno do web repassa code e state; a troca do código acontece aqui. */
    public function callback(Request $request, ManagePaymentAccount $accounts): JsonResponse
    {
        $this->authorizeIntegrations();
        $data = $request->validate(['state' => ['required', 'string', 'max:200'], 'code' => ['required', 'string', 'max:300']]);
        $accounts->complete($data['state'], $data['code']);

        return $this->show();
    }

    public function disconnect(Request $request, ManagePaymentAccount $accounts): JsonResponse
    {
        $this->authorizeIntegrations();
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $accounts->disconnect($this->account(), $data['reason']);

        return $this->show();
    }

    public function syncTerminals(ManagePaymentAccount $accounts): JsonResponse
    {
        $this->authorizeIntegrations();
        $accounts->syncTerminals($this->account());

        return $this->show();
    }

    public function bindTerminal(Request $request, string $terminal, ManagePaymentAccount $accounts): JsonResponse
    {
        $this->authorizeIntegrations();
        $data = $request->validate(['unit_id' => ['nullable', 'uuid'], 'label' => ['required', 'string', 'min:1', 'max:40']]);
        $row = PaymentTerminal::query()->whereKey($terminal)->first() ?? throw new NotFoundHttpException;
        $unit = isset($data['unit_id']) ? ($this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException) : null;
        $accounts->bindTerminal($row, $unit, $data['label']);

        return $this->show();
    }

    public function bindUnit(Request $request, string $unit, ManagePaymentAccount $accounts): JsonResponse
    {
        $this->authorizeIntegrations();
        $model = $this->context->accessibleUnit($unit) ?? throw new NotFoundHttpException;
        $data = $request->validate([
            'street_name' => ['required', 'string', 'max:120'], 'street_number' => ['required', 'string', 'max:20'], 'city_name' => ['required', 'string', 'max:80'],
            'state_name' => ['required', 'string', 'max:80'], 'reference' => ['nullable', 'string', 'max:120'],
        ]);
        $location = array_filter($data, fn ($v) => $v !== null) + array_filter(['latitude' => $model->latitude !== null ? (float) $model->latitude : null,
            'longitude' => $model->longitude !== null ? (float) $model->longitude : null], fn ($v) => $v !== null);
        $accounts->bindUnit($this->account(), $model, $location);

        return $this->show();
    }

    private function account(): PaymentProviderAccount
    {
        return PaymentProviderAccount::activeFor(ManagePaymentAccount::PROVIDER, ManagePaymentAccount::environment())
            ?? throw new BusinessRuleException('provider_disconnected', 'Conecte a conta do Mercado Pago primeiro.', 409);
    }

    private function authorizeIntegrations(): void
    {
        if (! $this->context->can(Permission::CheckoutIntegrations)) {
            throw new NotFoundHttpException;
        }
    }
}
