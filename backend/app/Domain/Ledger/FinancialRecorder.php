<?php

namespace App\Domain\Ledger;

use App\Exceptions\BusinessRuleException;
use App\Models\LedgerEntry;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Único caminho que grava o registro financeiro (1.24b, ADR-0010).
 *
 * - Idempotente: a mesma event_key nunca gera dois lançamentos (índice único). Repetir devolve o
 *   que já existe; nada de reconhecimento em dobro entre comanda, recebível, caixa e conciliação.
 * - Sempre dentro da transação da operação que o originou.
 * - Competência e liquidação separadas; o sinal de cada efeito é conferido com a natureza.
 * - Período encerrado (1.29) não aceita lançamento novo naquela competência/liquidação.
 */
final class FinancialRecorder
{
    public function __construct(private readonly PeriodGuard $guard) {}

    /**
     * @param  array{result_cents?: int, cash_cents?: int, occurred_on: string, competence?: string|null, settled_on?: string|null,
     *               due_on?: string|null, origin_type: string, origin_id?: string|null, description: string, chart_account_id?: string|null,
     *               cost_center_id?: string|null, counterparty_id?: string|null, financial_account_id?: string|null, group_id?: string|null,
     *               reversal_of?: string|null, created_by?: string|null}  $data
     */
    public function post(Unit $unit, string $eventKey, LedgerNature $nature, array $data): ?LedgerEntry
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Lançamento financeiro só dentro da transação da operação.');
        }
        $existing = self::byKey($unit->organization_id, $eventKey);
        if ($existing !== null) {
            return $existing;
        }
        $result = (int) ($data['result_cents'] ?? 0);
        $cash = (int) ($data['cash_cents'] ?? 0);
        if ($result === 0 && $cash === 0) {
            return null; // nada a registrar (ex.: comanda de cortesia)
        }
        if (! isset($data['reversal_of'])) {
            $this->assertSigns($nature, $result, $cash);
        }
        $competence = $result !== 0 ? self::month($data['competence'] ?? $data['occurred_on']) : (isset($data['competence']) ? self::month($data['competence']) : null);
        $settled = $cash !== 0 ? ($data['settled_on'] ?? $data['occurred_on']) : null;
        $this->guard->assertOpen($unit, $competence, $settled);

        try {
            return DB::transaction(fn () => tap((new LedgerEntry)->forceFill([
                'organization_id' => $unit->organization_id, 'unit_id' => $unit->id, 'fiscal_entity_id' => $unit->fiscal_entity_id, 'event_key' => mb_substr($eventKey, 0, 120),
                'nature' => $nature->value, 'chart_account_id' => $data['chart_account_id'] ?? ChartOfAccounts::id($nature->chartKey(), $unit->organization_id),
                'cost_center_id' => $data['cost_center_id'] ?? null, 'counterparty_id' => $data['counterparty_id'] ?? null,
                'financial_account_id' => $cash !== 0 ? ($data['financial_account_id'] ?? null) : null,
                'result_cents' => $result, 'cash_cents' => $cash, 'occurred_on' => $data['occurred_on'], 'competence' => $competence,
                'due_on' => $data['due_on'] ?? null, 'settled_on' => $settled, 'origin_type' => $data['origin_type'], 'origin_id' => $data['origin_id'] ?? null,
                'group_id' => $data['group_id'] ?? null, 'description' => mb_substr($data['description'], 0, 160),
                'reversal_of' => $data['reversal_of'] ?? null, 'created_by' => $data['created_by'] ?? auth()->id(), 'created_at' => now(),
            ]))->save());
        } catch (UniqueConstraintViolationException) {
            // outra transação gravou o mesmo fato primeiro
            return self::byKey($unit->organization_id, $eventKey);
        }
    }

    public static function byKey(string $organizationId, string $eventKey): ?LedgerEntry
    {
        return LedgerEntry::query()->withoutGlobalScope('organization')->where('organization_id', $organizationId)->where('event_key', $eventKey)->first();
    }

    /**
     * Estorno de um lançamento: valores opostos, ligado ao original. Data do estorno: a informada
     * (ex.: devolução no dia em que aconteceu) ou, sem ela, a competência original se ainda aberta.
     */
    public function reverse(LedgerEntry $original, string $eventKey, string $description, ?string $on = null): ?LedgerEntry
    {
        if ($original->reversal_of !== null) {
            throw new LogicException('Estorno de estorno não é permitido: lance de novo.');
        }
        $already = LedgerEntry::query()->withoutGlobalScope('organization')->where('reversal_of', $original->id)->first();
        if ($already !== null) {
            return $already;
        }
        $unit = Unit::query()->withoutGlobalScope('organization')->findOrFail($original->unit_id);
        $date = $on ?? $this->guard->firstOpenDate($unit, $original->competence?->toDateString() ?? (string) $original->settled_on?->toDateString());

        return $this->post($unit, $eventKey, LedgerNature::from($original->nature), [
            'result_cents' => -$original->result_cents, 'cash_cents' => -$original->cash_cents,
            'occurred_on' => $date, 'competence' => $original->result_cents !== 0 ? $date : null, 'settled_on' => $original->cash_cents !== 0 ? $date : null,
            'origin_type' => $original->origin_type, 'origin_id' => $original->origin_id, 'description' => $description,
            'chart_account_id' => $original->chart_account_id, 'cost_center_id' => $original->cost_center_id,
            'counterparty_id' => $original->counterparty_id, 'financial_account_id' => $original->financial_account_id,
            'group_id' => $original->group_id, 'reversal_of' => $original->id,
        ]);
    }

    /**
     * Lançamentos ativos (não estornados, nem eles mesmos estornos) de uma origem.
     *
     * @return Collection<int, LedgerEntry>
     */
    public static function active(string $originType, string $originId, ?string $keyPrefix = null): Collection
    {
        return LedgerEntry::query()->where('origin_type', $originType)->where('origin_id', $originId)->whereNull('reversal_of')
            ->whereNotIn('id', LedgerEntry::query()->whereNotNull('reversal_of')->select('reversal_of'))
            ->when($keyPrefix !== null, fn ($q) => $q->where('event_key', 'like', addcslashes((string) $keyPrefix, '%_\\').'%'))
            ->orderBy('created_at')->get();
    }

    private function assertSigns(LedgerNature $nature, int $result, int $cash): void
    {
        $effects = $nature->effects();
        foreach (['result' => $result, 'cash' => $cash] as $which => $value) {
            $allowed = $effects[$which];
            $ok = $value === 0 || $allowed === '±' || ($allowed === '+' && $value > 0) || ($allowed === '-' && $value < 0);
            if (! $ok) {
                throw new BusinessRuleException('invalid_financial_nature', "A natureza \"{$nature->label()}\" não admite esse efeito no ".($which === 'result' ? 'resultado' : 'caixa').'.', 422);
            }
        }
    }

    public static function month(string $date): string
    {
        return CarbonImmutable::parse(substr($date, 0, 10))->startOfMonth()->toDateString();
    }
}
