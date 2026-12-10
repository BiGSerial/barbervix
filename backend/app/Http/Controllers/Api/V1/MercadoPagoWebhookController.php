<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Checkout\ManageCheckout;
use App\Actions\Checkout\ManagePaymentAccount;
use App\Http\Controllers\Controller;
use App\Models\CheckoutAttempt;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Notificações de Orders do Mercado Pago (1.33c). Assinatura x-signature (HMAC-SHA256 do manifesto
 * "id:{data.id em minúsculas};request-id:{x-request-id};ts:{ts};"). O corpo NUNCA é usado como verdade:
 * só aponta qual ordem consultar. A barbearia vem da tabela central de rotas, não do corpo.
 * Resposta sempre rápida e genérica (200/401) para não revelar nada a quem sonda o endereço.
 */
final class MercadoPagoWebhookController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, ManageCheckout $checkout): JsonResponse
    {
        if (! ManagePaymentAccount::enabled()) {
            return response()->json(['ok' => true]);
        }
        $dataId = (string) $request->query('data_id', (string) $request->query('data.id', ''));
        $type = (string) $request->query('type', (string) $request->input('type', ''));
        $requestId = mb_substr((string) $request->header('x-request-id', ''), 0, 80);
        $valid = self::verify((string) $request->header('x-signature', ''), $dataId, $requestId, (string) config('checkout.mercadopago.webhook_secret'));
        $central = Tenancy::centralDb();

        if (! $valid || $type !== 'order' || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $dataId)) {
            if ($dataId !== '' && strlen($dataId) <= 80) {
                $central->table('payment_webhook_events')->insertOrIgnore(['id' => (string) Str::uuid7(), 'provider' => 'mercadopago', 'topic' => mb_substr($type ?: 'unknown', 0, 40),
                    'resource_id' => $dataId, 'request_id' => $requestId ?: null, 'signature_valid' => $valid, 'outcome' => 'rejected', 'received_at' => now()]);
            }

            return response()->json(['ok' => false], $valid ? 200 : 401);
        }

        $route = $central->table('payment_routes')->where('provider', 'mercadopago')->where('environment', ManagePaymentAccount::environment())
            ->where('kind', 'order')->where('external_id', $dataId)->value('organization_id');
        $eventId = (string) Str::uuid7();
        $inserted = $central->table('payment_webhook_events')->insertOrIgnore(['id' => $eventId, 'provider' => 'mercadopago', 'topic' => 'order', 'resource_id' => $dataId,
            'request_id' => $requestId ?: null, 'external_user_id' => mb_substr((string) $request->input('user_id', ''), 0, 40) ?: null, 'signature_valid' => true,
            'outcome' => $route === null ? 'ignored' : 'received', 'organization_id' => $route, 'received_at' => now()]);
        if ($inserted === 0 || $route === null) {
            return response()->json(['ok' => true]); // repetido ou ordem que não é de nenhuma barbearia daqui
        }

        $organization = $context->withoutTenancy(fn () => Organization::query()->whereKey($route)->first());
        if ($organization !== null) {
            $run = fn () => $context->asOrganization($organization, function () use ($dataId, $checkout) {
                $attempt = CheckoutAttempt::query()->where('provider', 'mercadopago')->where('external_id', $dataId)->first();
                if ($attempt !== null) {
                    $checkout->refresh($attempt); // consulta autenticada decide
                }
            });
            try {
                Tenancy::enabled() ? Tenancy::run($organization, $run) : $run();
                $central->table('payment_webhook_events')->where('id', $eventId)->update(['outcome' => 'processed', 'processed_at' => now()]);
            } catch (\Throwable $e) {
                report($e);
                // a conciliação periódica consulta de novo; não pedimos reenvio
            }
        }

        return response()->json(['ok' => true]);
    }

    public static function verify(string $header, string $dataId, string $requestId, string $secret): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[trim($k)] = trim($v);
        }
        $ts = $parts['ts'] ?? '';
        $v1 = $parts['v1'] ?? '';
        if ($ts === '' || ! ctype_digit($ts) || ! preg_match('/^[0-9a-f]{64}$/', $v1)) {
            return false;
        }
        $manifest = ($dataId !== '' ? 'id:'.strtolower($dataId).';' : '').($requestId !== '' ? 'request-id:'.$requestId.';' : '').'ts:'.$ts.';';

        return hash_equals(hash_hmac('sha256', $manifest, $secret), $v1);
    }
}
