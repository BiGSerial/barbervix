<?php

namespace App\Actions\Displays;

use App\Audit\AuditLogger;
use App\Domain\Display\DisplayToken;
use App\Exceptions\BusinessRuleException;
use App\Models\Display;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Telas do painel: cadastro, pareamento e desconexão (regras T1, T3 e T4 da 1.5). */
final class ManageDisplay
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @param  array{unit_id?: string, name?: string, sectors?: list<string>|null, show_professional?: bool, sound?: bool, highlight_sec?: int, history_count?: int, layout?: string, status?: string}  $data */
    public function save(?Display $display, array $data, ?Unit $unit = null): Display
    {
        return DB::transaction(function () use ($display, $data, $unit) {
            if (array_key_exists('sectors', $data)) {
                $data['sectors'] = $this->normalizeSectors($data['sectors']);
            }
            if ($display === null) {
                $display = Display::create(['unit_id' => $unit?->id] + $data);
                $this->audit->record('display.created', $display, null, $display->only(['name']), $display->unit_id);

                return $display;
            }
            $before = $display->getAttributes();
            $display->fill($data);
            if (($data['status'] ?? null) === 'inactive') {
                $this->revoke($display); // tela desativada perde o acesso na hora (T4)
            }
            $display->save();
            [$old, $new] = AuditLogger::diff($before, $display);
            unset($old['token_hash'], $new['token_hash'], $old['pairing_code_hash'], $new['pairing_code_hash']);
            if ($new !== []) {
                $this->audit->record('display.updated', $display, $old, $new, $display->unit_id);
            }

            return $display;
        });
    }

    /**
     * Gera o código de pareamento e invalida o token atual (T3).
     *
     * @return array{code: string, expires_at: CarbonImmutable}
     */
    public function startPairing(Display $display): array
    {
        if ($display->status !== 'active') {
            throw new BusinessRuleException('display_inactive', 'Ative a tela antes de conectar a TV.', 409);
        }
        $expires = CarbonImmutable::now()->addMinutes(DisplayToken::CODE_TTL_MIN);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = DisplayToken::newCode();
            $hash = DisplayToken::codeHash($code);
            try {
                DB::transaction(function () use ($display, $hash, $expires) {
                    // Código vencido de outra tela não pode bloquear um novo igual.
                    $this->context->withoutTenancy(fn () => Display::query()->where('pairing_code_hash', $hash)
                        ->where('pairing_expires_at', '<=', now())->update(['pairing_code_hash' => null, 'pairing_expires_at' => null]));
                    $this->revoke($display);
                    $display->forceFill(['pairing_code_hash' => $hash, 'pairing_expires_at' => $expires])->save();
                    $this->audit->record('display.pairing_started', $display, null, ['validade' => DisplayToken::CODE_TTL_MIN.' min'], $display->unit_id);
                });

                return ['code' => $code, 'expires_at' => $expires];
            } catch (QueryException $e) {
                if ($e->getCode() !== '23505') {
                    throw $e;
                }
                $display->refresh(); // colisão rara com código ativo de outra tela: tenta outro
            }
        }
        throw new BusinessRuleException('pairing_unavailable', 'Não foi possível gerar o código agora. Tente de novo.', 503);
    }

    /** A TV troca o código por um token de aparelho (uso único). Devolve o token em claro uma única vez. */
    public function pair(string $code): string
    {
        return DB::transaction(function () use ($code) {
            /** @var Display|null $display */
            $display = $this->context->withoutTenancy(fn () => Display::query()
                ->where('pairing_code_hash', DisplayToken::codeHash($code))
                ->where('pairing_expires_at', '>', now())->where('status', 'active')->lockForUpdate()->first());
            if ($display === null) {
                throw new BusinessRuleException('invalid_code', 'Código inválido ou vencido. Gere um novo código no sistema.', 422);
            }
            $token = DisplayToken::newToken();
            $display->forceFill([
                'token_hash' => DisplayToken::tokenHash($token), 'pairing_code_hash' => null, 'pairing_expires_at' => null,
                'paired_at' => now(), 'last_seen_at' => now(),
            ])->save();
            $this->audit->record('display.paired', $display, null, null, $display->unit_id, $display->organization_id);

            return $token;
        });
    }

    public function disconnect(Display $display): Display
    {
        return DB::transaction(function () use ($display) {
            $this->revoke($display);
            $display->save();
            $this->audit->record('display.disconnected', $display, null, null, $display->unit_id);

            return $display;
        });
    }

    private function revoke(Display $display): void
    {
        $display->forceFill(['token_hash' => null, 'pairing_code_hash' => null, 'pairing_expires_at' => null, 'paired_at' => null]);
    }

    /**
     * @param  list<string>|null  $sectors
     * @return list<string>|null
     */
    private function normalizeSectors(?array $sectors): ?array
    {
        $clean = array_values(array_unique(array_filter(array_map(fn ($s) => trim((string) $s), $sectors ?? []), fn ($s) => $s !== '')));

        return $clean === [] ? null : $clean;
    }
}
