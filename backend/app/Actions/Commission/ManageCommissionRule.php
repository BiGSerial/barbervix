<?php

namespace App\Actions\Commission;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\CommissionRule;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Regras de comissão com vigência (C1–C3). Regras não são editadas. */
final class ManageCommissionRule
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{type: string, percent_bp?: int|null, amount_cents?: int|null, pays_courtesy?: bool, unit_id?: string|null, professional_id?: string|null, service_id?: string|null, valid_from: string}  $data
     */
    public function create(array $data): CommissionRule
    {
        $unit = isset($data['unit_id']) ? Unit::query()->whereKey($data['unit_id'])->first() : null;
        $fields = [];
        if (isset($data['unit_id']) && $unit === null) {
            $fields['unit_id'][] = 'Unidade não encontrada.';
        }
        if (isset($data['professional_id']) && ! Professional::query()->whereKey($data['professional_id'])->exists()) {
            $fields['professional_id'][] = 'Profissional não encontrado.';
        }
        if (isset($data['service_id']) && ! Service::query()->whereKey($data['service_id'])->exists()) {
            $fields['service_id'][] = 'Serviço não encontrado.';
        }
        $today = self::today($unit);
        if ($data['valid_from'] < $today) {
            $fields['valid_from'][] = 'O início não pode estar no passado.';
        }
        if ($fields !== []) {
            throw new BusinessRuleException('validation_failed', 'Confira os campos destacados.', 422, $fields);
        }

        return DB::transaction(function () use ($data) {
            // Serializa a criação de regras da organização para a checagem de sobreposição (C2).
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['commission_rules:'.app(TenantContext::class)->organizationId()]);
            $from = $data['valid_from'];
            $sameScope = CommissionRule::query()
                ->where(fn ($q) => isset($data['unit_id']) ? $q->where('unit_id', $data['unit_id']) : $q->whereNull('unit_id'))
                ->where(fn ($q) => isset($data['professional_id']) ? $q->where('professional_id', $data['professional_id']) : $q->whereNull('professional_id'))
                ->where(fn ($q) => isset($data['service_id']) ? $q->where('service_id', $data['service_id']) : $q->whereNull('service_id'))
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $from))
                ->lockForUpdate()->get();
            foreach ($sameScope as $existing) {
                $startsBefore = $existing->valid_from->toDateString() < $from;
                if ($startsBefore && $existing->valid_until === null) {
                    $until = CarbonImmutable::parse($from)->subDay()->toDateString();
                    $existing->forceFill(['valid_until' => $until])->save();
                    $this->audit->record('commission_rule.ended', $existing, ['valid_until' => null], ['valid_until' => self::br($until), 'reason' => 'Substituída por nova regra'], $existing->unit_id);

                    continue;
                }
                throw new BusinessRuleException('rule_overlap', 'Já existe regra para o mesmo alcance neste período ('.$existing->valueLabel().' desde '.self::br($existing->valid_from->toDateString()).'). Encerre-a ou escolha outra data.', 409, ['valid_from' => ['Período sobreposto.']]);
            }
            $rule = CommissionRule::create([
                'unit_id' => $data['unit_id'] ?? null, 'professional_id' => $data['professional_id'] ?? null, 'service_id' => $data['service_id'] ?? null,
                'type' => $data['type'],
                'percent_bp' => $data['type'] === CommissionRule::PERCENT ? ($data['percent_bp'] ?? null) : null,
                'amount_cents' => $data['type'] === CommissionRule::FIXED ? ($data['amount_cents'] ?? null) : null,
                'pays_courtesy' => (bool) ($data['pays_courtesy'] ?? false), 'valid_from' => $from, 'created_by' => auth()->id(),
            ]);
            $rule->load(['unit', 'professional', 'service']);
            $this->audit->record('commission_rule.created', $rule, null, ['rule' => $rule->label(), 'valid_from' => self::br($from)], $rule->unit_id);

            return $rule;
        });
    }

    public function end(CommissionRule $rule, string $until): CommissionRule
    {
        $today = self::today($rule->unit);
        if ($until < $today || $until < $rule->valid_from->toDateString()) {
            throw new BusinessRuleException('validation_failed', 'O fim não pode ser antes de hoje nem do início.', 422, ['valid_until' => ['Data inválida.']]);
        }
        if ($rule->valid_until !== null && $rule->valid_until->toDateString() < $today) {
            throw new BusinessRuleException('rule_finished', 'Esta regra já terminou.', 409);
        }

        return DB::transaction(function () use ($rule, $until) {
            $old = $rule->valid_until?->toDateString();
            $rule->forceFill(['valid_until' => $until])->save();
            $this->audit->record('commission_rule.ended', $rule, ['valid_until' => $old ? self::br($old) : null], ['valid_until' => self::br($until)], $rule->unit_id);

            return $rule;
        });
    }

    public function delete(CommissionRule $rule): void
    {
        if ($rule->valid_from->toDateString() <= self::today($rule->unit)) {
            throw new BusinessRuleException('rule_started', 'Regra que já começou não é excluída: encerre-a.', 409);
        }
        DB::transaction(function () use ($rule) {
            $this->audit->record('commission_rule.deleted', $rule, ['rule' => $rule->label(), 'valid_from' => self::br($rule->valid_from->toDateString())], null, $rule->unit_id);
            $rule->delete();
        });
    }

    /** "Hoje" no fuso da unidade da regra; regra geral usa o fuso da primeira unidade da barbearia. */
    public static function today(?Unit $unit): string
    {
        $tz = $unit->timezone ?? Unit::query()->orderBy('created_at')->value('timezone') ?? 'America/Sao_Paulo';

        return CarbonImmutable::now()->setTimezone((string) $tz)->toDateString();
    }

    private static function br(string $date): string
    {
        return CarbonImmutable::parse($date)->format('d/m/Y');
    }
}
