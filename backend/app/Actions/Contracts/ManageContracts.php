<?php

namespace App\Actions\Contracts;

use App\Audit\AuditLogger;
use App\Domain\Contracts\ContractKind;
use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\ProfessionalContract;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Vínculos dos profissionais (1.24c). Regras:
 * V1 um vínculo por vez por profissional (sem sobreposição);
 * V2 novo vínculo a partir de uma data encerra o anterior na véspera;
 * V3 vínculo não muda de tipo nem de início depois de criado (histórico); corrige-se encerrando e criando outro;
 * V4 não começa antes de um acerto já emitido para o profissional (o recibo assinado não muda);
 * V5 salário e aluguel são informados pela barbearia, nunca calculados aqui.
 */
final class ManageContracts
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function create(Professional $professional, array $data, User $actor): ProfessionalContract
    {
        $kind = ContractKind::from((string) $data['kind']);
        $starts = (string) $data['starts_on'];
        $ends = isset($data['ends_on']) ? (string) $data['ends_on'] : null;
        if ($ends !== null && $ends < $starts) {
            throw new BusinessRuleException('invalid_period', 'O fim não pode ser antes do início.', 422, ['ends_on' => ['Data inválida.']]);
        }
        $lastPayout = DB::table('commission_payouts')->where('professional_id', $professional->id)->where('status', '!=', 'cancelled')->max('period_to');
        if ($lastPayout !== null && $starts <= substr((string) $lastPayout, 0, 10)) {
            throw new BusinessRuleException('contract_before_payout', 'Já há acerto emitido até '.CarbonImmutable::parse($lastPayout)->format('d/m/Y').'. O novo vínculo começa depois dele.', 409, ['starts_on' => ['Data anterior a um acerto emitido.']]);
        }
        $this->assertKindFields($kind, $data);

        return DB::transaction(function () use ($professional, $data, $actor, $kind, $starts, $ends) {
            DB::table('professionals')->where('id', $professional->id)->lockForUpdate()->first();
            $current = ProfessionalContract::query()->where('professional_id', $professional->id)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $starts))->orderByDesc('starts_on')->get();
            foreach ($current as $previous) {
                if ($previous->starts_on->toDateString() >= $starts) {
                    throw new BusinessRuleException('contract_overlap', 'Já existe vínculo começando nessa data ou depois. Encerre-o antes.', 409, ['starts_on' => ['Sobrepõe outro vínculo.']]);
                }
                $previous->forceFill(['ends_on' => CarbonImmutable::parse($starts)->subDay()->toDateString(), 'ended_by' => $actor->id, 'end_reason' => 'Substituído por novo vínculo'])->save();
            }
            $contract = new ProfessionalContract([
                'professional_id' => $professional->id, 'kind' => $kind->value, 'starts_on' => $starts, 'ends_on' => $ends,
                'fiscal_entity_id' => $data['fiscal_entity_id'] ?? null, 'reference' => $data['reference'] ?? null, 'signed_on' => $data['signed_on'] ?? null,
                'union_registered_on' => $kind === ContractKind::Partner ? ($data['union_registered_on'] ?? null) : null,
                'salary_cents' => $kind === ContractKind::Employee ? ($data['salary_cents'] ?? null) : null,
                'chair_rent_cents' => $kind === ContractKind::ChairRenter ? ($data['chair_rent_cents'] ?? null) : null,
                'chair_rent_period' => $kind === ContractKind::ChairRenter ? ($data['chair_rent_period'] ?? 'month') : null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null, 'created_by' => $actor->id,
            ]);
            try {
                $contract->save();
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'professional_contracts_no_overlap')) {
                    throw new BusinessRuleException('contract_overlap', 'O período sobrepõe outro vínculo deste profissional.', 409, ['starts_on' => ['Sobrepõe outro vínculo.']]);
                }
                throw $e;
            }
            $this->audit->record('contract.created', $contract, null, $this->view($contract, $professional));

            return $contract;
        });
    }

    /**
     * Só dados que não mudam o enquadramento: referência, datas de assinatura/homologação, valores informados, observação.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(ProfessionalContract $contract, array $data): ProfessionalContract
    {
        $kind = $contract->kindEnum();
        $this->assertKindFields($kind, $data + $contract->only(['salary_cents', 'chair_rent_cents']));

        return DB::transaction(function () use ($contract, $data, $kind) {
            $before = $this->view($contract, $contract->professional);
            $allowed = ['reference', 'signed_on', 'notes', 'fiscal_entity_id'];
            $fields = array_intersect_key($data, array_flip(array_merge($allowed, match ($kind) {
                ContractKind::Partner => ['union_registered_on'],
                ContractKind::Employee => ['salary_cents'],
                ContractKind::ChairRenter => ['chair_rent_cents', 'chair_rent_period'],
                default => [],
            })));
            $contract->fill($fields)->save();
            $this->audit->record('contract.updated', $contract, $before, $this->view($contract, $contract->professional));

            return $contract;
        });
    }

    public function end(ProfessionalContract $contract, string $endsOn, string $reason, User $actor): ProfessionalContract
    {
        if ($endsOn < $contract->starts_on->toDateString()) {
            throw new BusinessRuleException('invalid_period', 'O fim não pode ser antes do início.', 422, ['ends_on' => ['Data inválida.']]);
        }
        if ($contract->ends_on !== null && $contract->ends_on->toDateString() < $endsOn) {
            throw new BusinessRuleException('contract_already_ended', 'Este vínculo já terminou antes dessa data.', 409);
        }

        return DB::transaction(function () use ($contract, $endsOn, $reason, $actor) {
            $before = $contract->ends_on?->toDateString();
            $contract->forceFill(['ends_on' => $endsOn, 'ended_by' => $actor->id, 'end_reason' => $reason])->save();
            $this->audit->record('contract.ended', $contract, ['ends_on' => $before], ['ends_on' => CarbonImmutable::parse($endsOn)->format('d/m/Y'), 'reason' => $reason]);

            return $contract;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function assertKindFields(ContractKind $kind, array $data): void
    {
        if ($kind === ContractKind::ChairRenter && empty($data['chair_rent_cents'])) {
            throw new BusinessRuleException('chair_rent_required', 'Informe o valor do aluguel da cadeira.', 422, ['chair_rent_cents' => ['Obrigatório para locatário.']]);
        }
    }

    /** @return array<string, string> */
    private function view(ProfessionalContract $c, Professional $p): array
    {
        return array_filter([
            'professional' => $p->display_name, 'kind' => $c->kindEnum()->label(),
            'starts_on' => $c->starts_on->format('d/m/Y'), 'ends_on' => $c->ends_on?->format('d/m/Y'),
            'reference' => $c->reference, 'union_registered_on' => $c->union_registered_on?->format('d/m/Y'),
            'salary' => $c->salary_cents !== null ? Money::format($c->salary_cents) : null,
            'chair_rent' => $c->chair_rent_cents !== null ? Money::format($c->chair_rent_cents) : null,
        ], fn ($v) => $v !== null);
    }
}
