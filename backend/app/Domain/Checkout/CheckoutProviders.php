<?php

namespace App\Domain\Checkout;

use App\Actions\Checkout\ManagePaymentAccount;
use App\Domain\Checkout\MercadoPago\MercadoPagoCheckoutProvider;
use App\Domain\Checkout\MercadoPago\MercadoPagoClient;
use App\Models\CheckoutAttempt;
use App\Models\PaymentProviderAccount;

/**
 * Escolhe o provedor da barbearia: Mercado Pago quando a integração está ligada no servidor e a
 * conta do estabelecimento está conectada; senão o simulador (só fora de produção); senão nenhum.
 */
final class CheckoutProviders
{
    public function current(): ?CheckoutProvider
    {
        if (ManagePaymentAccount::enabled()) {
            $account = PaymentProviderAccount::activeFor(ManagePaymentAccount::PROVIDER, ManagePaymentAccount::environment());
            if ($account !== null) {
                return $this->mercadoPago($account);
            }
        }

        return SimulatedCheckoutProvider::enabled() ? app(SimulatedCheckoutProvider::class) : null;
    }

    /** Provedor de uma tentativa já criada (a conta dela, mesmo que outra tenha sido conectada depois). */
    public function forAttempt(CheckoutAttempt $attempt): ?CheckoutProvider
    {
        if ($attempt->provider === 'simulator') {
            return SimulatedCheckoutProvider::enabled() ? app(SimulatedCheckoutProvider::class) : null;
        }
        $account = $attempt->account_id !== null ? PaymentProviderAccount::query()->whereKey($attempt->account_id)->first() : null;

        return $account !== null ? $this->mercadoPago($account) : null;
    }

    private function mercadoPago(PaymentProviderAccount $account): MercadoPagoCheckoutProvider
    {
        return new MercadoPagoCheckoutProvider($account, app(MercadoPagoClient::class), app(ManagePaymentAccount::class));
    }
}
