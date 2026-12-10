<?php

namespace App\Actions\Checkout;

use App\Audit\AuditLogger;
use App\Domain\Checkout\MercadoPago\MercadoPagoClient;
use App\Exceptions\BusinessRuleException;
use App\Models\CheckoutAttempt;
use App\Models\PaymentOauthState;
use App\Models\PaymentProviderAccount;
use App\Models\PaymentTerminal;
use App\Models\PaymentUnitBinding;
use App\Models\Unit;
use App\Support\Crypto\SegregatedKey;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Conta Mercado Pago do estabelecimento (OAuth authorization code + state de uso único + PKCE),
 * renovação com rotação do refresh_token (uso único, conforme a documentação), desconexão,
 * lojas/caixas por unidade e maquininhas. Tokens cifrados com CHECKOUT_TOKEN_KEY.
 */
final class ManagePaymentAccount
{
    public const PROVIDER = 'mercadopago';

    public function __construct(private readonly AuditLogger $audit, private readonly MercadoPagoClient $client) {}

    public static function enabled(): bool
    {
        $env = (string) config('checkout.mercadopago.environment');

        return (bool) config('checkout.mercadopago.enabled') && in_array($env, ['sandbox', 'production'], true)
            && ($env === 'sandbox' || (bool) config('checkout.mercadopago.production_enabled'));
    }

    public static function environment(): string
    {
        return (string) config('checkout.mercadopago.environment');
    }

    /** Monta a URL de autorização; o state só existe na URL (aqui fica o hash). */
    public function start(): string
    {
        $this->guard();
        $state = Str::random(48);
        $verifier = Str::random(64);
        PaymentOauthState::query()->create([
            'user_id' => auth()->id(), 'provider' => self::PROVIDER, 'environment' => self::environment(), 'state_hash' => hash('sha256', $state),
            'code_verifier' => self::crypt()->encryptString($verifier), 'expires_at' => now()->addMinutes(10), 'created_at' => now(),
        ]);
        $q = ['client_id' => (string) config('checkout.mercadopago.client_id'), 'response_type' => 'code', 'platform_id' => 'mp', 'state' => $state,
            'redirect_uri' => (string) config('checkout.mercadopago.redirect_uri')];
        if (config('checkout.mercadopago.pkce')) {
            $q += ['code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'];
        }

        return config('checkout.mercadopago.auth_url').'?'.http_build_query($q);
    }

    /** Retorno do OAuth: state de uso único, da mesma pessoa e barbearia; troca o código no servidor. */
    public function complete(string $state, string $code): PaymentProviderAccount
    {
        $this->guard();
        $row = DB::transaction(function () use ($state) {
            $s = PaymentOauthState::query()->where('state_hash', hash('sha256', $state))->lockForUpdate()->first();
            if ($s === null || $s->used_at !== null || $s->expires_at->isPast() || $s->user_id !== auth()->id() || $s->environment !== self::environment()) {
                throw new BusinessRuleException('provider_oauth_state_invalid', 'Autorização expirada ou de outra sessão. Comece de novo.', 403);
            }
            $s->forceFill(['used_at' => now()])->save();

            return $s;
        });
        $body = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => (string) config('checkout.mercadopago.redirect_uri')];
        if (config('checkout.mercadopago.pkce')) {
            $body['code_verifier'] = self::crypt()->decryptString($row->code_verifier);
        }
        try {
            $t = $this->client->token($body);
        } catch (ConnectionException) {
            throw new BusinessRuleException('provider_unavailable', 'Mercado Pago indisponível. Tente de novo.', 503);
        }
        $userId = (string) ($t['user_id'] ?? '');
        $live = isset($t['live_mode']) ? (bool) $t['live_mode'] : null;
        if ($userId === '' || ($live !== null && $live !== (self::environment() === 'production'))) {
            throw new BusinessRuleException('provider_account_mismatch', 'A conta autorizada não corresponde ao ambiente configurado.', 403);
        }

        try {
            return DB::transaction(function () use ($t, $userId, $live) {
                $this->claimRoute('account', $userId);
                $old = PaymentProviderAccount::query()->where('provider', self::PROVIDER)->where('environment', self::environment())->where('status', '<>', 'revoked')->lockForUpdate()->first();
                if ($old !== null && $old->external_user_id !== $userId) {
                    throw new BusinessRuleException('provider_account_mismatch', 'Já existe outra conta conectada. Desconecte antes.', 409);
                }
                $account = $old ?? new PaymentProviderAccount(['provider' => self::PROVIDER, 'environment' => self::environment(), 'external_user_id' => $userId]);
                $account->fill(self::tokenFields($t) + ['live_mode' => $live, 'status' => PaymentProviderAccount::ACTIVE, 'last_error' => null, 'connected_by' => auth()->id()]);
                $account->save();
                $this->audit->record('checkout.account_connected', $account, null, ['provider' => self::PROVIDER, 'environment' => self::environment(), 'external_user_id' => $userId]);

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('provider_account_mismatch', 'Esta conta do Mercado Pago já está ligada a outra barbearia.', 409);
        }
    }

    /**
     * Token válido para chamar a API. Renova sob trava (o refresh_token é de uso único e roda a
     * cada renovação): duas requisições simultâneas nunca usam o mesmo refresh_token.
     */
    public function accessToken(PaymentProviderAccount $account): string
    {
        if ($account->status !== PaymentProviderAccount::ACTIVE) {
            throw new BusinessRuleException('provider_disconnected', 'Conta do Mercado Pago desconectada ou expirada.', 409);
        }
        if ($account->expires_at === null || $account->expires_at->gt(now()->addDays(7))) {
            return self::crypt()->decryptString($account->access_token);
        }

        $result = DB::transaction(function () use ($account) {
            $locked = PaymentProviderAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if ($locked->expires_at !== null && $locked->expires_at->gt(now()->addDays(7))) {
                return self::crypt()->decryptString($locked->access_token); // outro processo já renovou
            }
            if ($locked->refresh_token === null) {
                $locked->forceFill(['status' => 'expired', 'last_error' => 'sem refresh_token (offline_access)'])->save();

                return null;
            }
            try {
                $t = $this->client->token(['grant_type' => 'refresh_token', 'refresh_token' => self::crypt()->decryptString($locked->refresh_token)]);
            } catch (BusinessRuleException $e) {
                // gravado e confirmado: não pode voltar atrás com a exceção (o refresh_token já não vale)
                $locked->forceFill(['status' => 'expired', 'last_error' => mb_substr($e->getMessage(), 0, 200)])->save();
                $this->audit->record('checkout.account_expired', $locked, null, ['reason' => 'renovação recusada']);

                return null;
            }
            $locked->forceFill(self::tokenFields($t) + ['refreshed_at' => now()])->save();

            return (string) $t['access_token'];
        });

        return $result ?? throw new BusinessRuleException('provider_disconnected', 'A autorização do Mercado Pago venceu. Conecte de novo.', 409);
    }

    /** Desconecta: só sem cobrança em andamento (para não perder confirmação). */
    public function disconnect(PaymentProviderAccount $account, string $reason): void
    {
        DB::transaction(function () use ($account, $reason) {
            $locked = PaymentProviderAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (CheckoutAttempt::query()->where('account_id', $locked->id)->whereIn('status', ['queued', 'pending', 'unknown'])->exists()) {
                throw new BusinessRuleException('checkout_in_progress', 'Há cobranças em andamento nesta conta. Conclua ou cancele antes.', 409);
            }
            $locked->forceFill(['status' => 'revoked', 'access_token' => '', 'refresh_token' => null, 'last_error' => null])->save();
            PaymentTerminal::query()->where('account_id', $locked->id)->update(['status' => 'disabled', 'current_attempt_id' => null]);
            Tenancy::centralDb()->table('payment_routes')->where('provider', self::PROVIDER)->where('environment', $locked->environment)
                ->where('kind', 'account')->where('external_id', $locked->external_user_id)->delete();
            $this->audit->record('checkout.account_disconnected', $locked, ['status' => 'active'], ['status' => 'revoked', 'reason' => $reason]);
        });
    }

    /** Atualiza a lista de maquininhas da conta (novas entram desligadas, sem unidade). */
    public function syncTerminals(PaymentProviderAccount $account): int
    {
        $token = $this->accessToken($account);
        $seen = 0;
        for ($offset = 0; $offset < 500; $offset += 50) {
            $r = $this->client->listTerminals($token, $offset);
            if (! $r->successful()) {
                throw new BusinessRuleException('provider_unavailable', 'Não foi possível listar as maquininhas ('.MercadoPagoClient::code($r).').', 503);
            }
            $items = (array) $r->json('data.terminals', []);
            foreach ($items as $t) {
                if (! is_array($t) || ! is_string($t['id'] ?? null)) {
                    continue;
                }
                $seen++;
                $row = PaymentTerminal::query()->firstOrNew(['account_id' => $account->id, 'external_id' => mb_substr($t['id'], 0, 80)]);
                if (! $row->exists) {
                    $row->fill(['label' => mb_substr($t['id'], -12), 'status' => 'disabled']);
                }
                $row->operating_mode = isset($t['operating_mode']) ? mb_substr((string) $t['operating_mode'], 0, 20) : null;
                $row->save();
            }
            if (count($items) < 50) {
                break;
            }
        }

        return $seen;
    }

    /** Liga a maquininha a uma unidade e ao modo PDV (necessário para receber ordens pela API). */
    public function bindTerminal(PaymentTerminal $terminal, ?Unit $unit, string $label): PaymentTerminal
    {
        $account = PaymentProviderAccount::query()->whereKey($terminal->account_id)->firstOrFail();
        if ($terminal->current_attempt_id !== null) {
            throw new BusinessRuleException('terminal_busy', 'A maquininha está com uma cobrança em andamento.', 409);
        }
        if ($unit !== null && $terminal->operating_mode !== 'PDV') {
            $r = $this->client->setupTerminal($this->accessToken($account), $terminal->external_id, 'PDV');
            if (! $r->successful()) {
                throw new BusinessRuleException('terminal_unavailable', 'O Mercado Pago não aceitou o modo PDV ('.MercadoPagoClient::code($r).'). Confira loja e caixa da maquininha.', 409);
            }
            $terminal->operating_mode = 'PDV';
        }
        $terminal->fill(['unit_id' => $unit?->id, 'label' => $label, 'status' => $unit !== null ? 'available' : 'disabled'])->save();
        $this->audit->record('checkout.terminal_bound', $terminal, null, ['unit' => $unit?->name, 'label' => $label]);

        return $terminal;
    }

    /**
     * Cria loja e caixa (POS) na conta para a unidade: base do QR dinâmico.
     *
     * @param  array<string, string|float>  $location
     */
    public function bindUnit(PaymentProviderAccount $account, Unit $unit, array $location): PaymentUnitBinding
    {
        $token = $this->accessToken($account);
        $existing = PaymentUnitBinding::query()->where('unit_id', $unit->id)->first();
        if ($existing !== null && $existing->pos_id !== null) {
            return $existing;
        }
        $ext = 'BV'.strtoupper(substr(str_replace('-', '', $unit->id), -20));
        $store = $this->client->createStore($token, $account->external_user_id, ['name' => mb_substr($unit->name, 0, 60), 'external_id' => $ext, 'location' => $location]);
        if (! $store->successful()) {
            throw new BusinessRuleException('provider_unavailable', 'Não foi possível criar a loja ('.MercadoPagoClient::code($store).').', 503);
        }
        $pos = $this->client->createPos($token, (string) Str::uuid7(), ['name' => mb_substr('Caixa '.$unit->name, 0, 45), 'external_store_id' => $ext, 'external_id' => $ext.'C1']);
        if (! $pos->successful()) {
            throw new BusinessRuleException('provider_unavailable', 'Não foi possível criar o caixa ('.MercadoPagoClient::code($pos).').', 503);
        }
        $binding = PaymentUnitBinding::query()->updateOrCreate(['unit_id' => $unit->id], [
            'account_id' => $account->id, 'external_store_id' => $ext, 'store_id' => (string) $store->json('id'), 'external_pos_id' => $ext.'C1', 'pos_id' => (string) $pos->json('id'),
        ]);
        $this->audit->record('checkout.unit_bound', $binding, null, ['unit' => $unit->name, 'external_pos_id' => $ext.'C1']);

        return $binding;
    }

    /** Registra no banco central a quem pertence a conta/ordem externa (roteamento de webhook). */
    public function claimRoute(string $kind, string $externalId, ?string $organizationId = null): void
    {
        $org = $organizationId ?? app(TenantContext::class)->organizationId();
        $central = Tenancy::centralDb()->table('payment_routes');
        $current = $central->where('provider', self::PROVIDER)->where('environment', self::environment())->where('kind', $kind)->where('external_id', $externalId)->value('organization_id');
        if ($current !== null && $current !== $org) {
            throw new BusinessRuleException('provider_account_mismatch', 'Esta conta do Mercado Pago já está ligada a outra barbearia.', 409);
        }
        if ($current === null) {
            Tenancy::centralDb()->table('payment_routes')->insert(['id' => (string) Str::uuid7(), 'provider' => self::PROVIDER, 'environment' => self::environment(),
                'kind' => $kind, 'external_id' => $externalId, 'organization_id' => $org, 'created_at' => now()]);
        }
    }

    public static function crypt(): Encrypter
    {
        return SegregatedKey::encrypter('checkout.token_key', 'CHECKOUT_TOKEN_KEY');
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private static function tokenFields(array $t): array
    {
        $refresh = $t['refresh_token'] ?? null;

        return [
            'access_token' => self::crypt()->encryptString((string) $t['access_token']),
            'refresh_token' => is_string($refresh) && $refresh !== '' ? self::crypt()->encryptString($refresh) : null,
            'scope' => isset($t['scope']) ? mb_substr((string) $t['scope'], 0, 200) : null,
            'expires_at' => isset($t['expires_in']) ? now()->addSeconds((int) $t['expires_in']) : null,
        ];
    }

    private function guard(): void
    {
        if (! self::enabled() || ! config('checkout.mercadopago.client_id') || ! config('checkout.mercadopago.redirect_uri')) {
            throw new BusinessRuleException('checkout_unavailable', 'Integração com o Mercado Pago desligada neste servidor.', 503);
        }
    }
}
