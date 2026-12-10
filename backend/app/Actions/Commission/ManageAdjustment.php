<?php

namespace App\Actions\Commission;

use App\Audit\AuditLogger;
use App\Domain\Agenda\Availability;
use App\Domain\Ledger\LedgerPostings;
use App\Exceptions\BusinessRuleException;
use App\Models\CommissionPayout;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Registrar e cancelar vale/adiantamento e bônus (1.15, K17–K21). Permissão checada no controller. */
final class ManageAdjustment
{
    public const MAX_DAYS_BACK = 31;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function create(Unit $unit, array $data, User $actor): ProfessionalAdjustment
    {
        $professional = Availability::professionalsOf($unit, (string) $data['professional_id'])[0]
            ?? throw new BusinessRuleException('professional_unavailable', 'Escolha um profissional ativo desta unidade.', 422, ['professional_id' => ['Profissional inválido.']]);
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->startOfDay();
        $date = (string) $data['occurred_on'];
        if ($date > $today->toDateString() || $date < $today->subDays(self::MAX_DAYS_BACK)->toDateString()) {
            throw new BusinessRuleException('invalid_date', 'A data precisa ser de hoje até '.self::MAX_DAYS_BACK.' dias atrás.', 422, ['occurred_on' => ['Data fora do permitido.']]);
        }
        $kind = (string) $data['kind'];

        return DB::transaction(function () use ($unit, $professional, $data, $actor, $date, $kind) {
            $adjustment = ProfessionalAdjustment::create([
                'unit_id' => $unit->id, 'professional_id' => $professional->id, 'kind' => $kind,
                'amount_cents' => (int) $data['amount_cents'], 'method' => $kind === ProfessionalAdjustment::ADVANCE ? (string) $data['method'] : null,
                'description' => trim((string) preg_replace('/\s+/u', ' ', (string) $data['description'])),
                'occurred_on' => $date, 'status' => ProfessionalConsumption::OPEN, 'created_by' => $actor->id,
            ]);
            $this->audit->record('adjustment.created', $adjustment, null, array_filter([
                'kind' => $adjustment->kindLabel(), 'professional' => $professional->display_name, 'amount' => Money::format($adjustment->amount_cents),
                'method' => $adjustment->method ? CommissionPayout::METHODS[$adjustment->method] : null, 'description' => $adjustment->description,
                'date' => CarbonImmutable::parse($date)->format('d/m/Y'),
            ]), $unit->id);
            app(LedgerPostings::class)->adjustment($adjustment); // 1.24b: vale sai do caixa; bônus é custo

            return $adjustment;
        });
    }

    public function cancel(ProfessionalAdjustment $adjustment, string $reason, User $actor): ProfessionalAdjustment
    {
        return DB::transaction(function () use ($adjustment, $reason, $actor) {
            $locked = ProfessionalAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ProfessionalConsumption::SETTLED) {
                throw new BusinessRuleException('adjustment_settled', 'Este lançamento já está num recibo e não pode ser cancelado.', 409);
            }
            if ($locked->status !== ProfessionalConsumption::OPEN) {
                throw new BusinessRuleException('invalid_status', 'Este lançamento já está cancelado.', 409);
            }
            $locked->forceFill(['status' => ProfessionalConsumption::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason])->save();
            $this->audit->record('adjustment.cancelled', $locked, ['status' => 'Em aberto'], [
                'status' => 'Cancelado', 'kind' => $locked->kindLabel(), 'amount' => Money::format($locked->amount_cents), 'reason' => $reason,
            ], $locked->unit_id);
            app(LedgerPostings::class)->adjustmentCancelled($locked, $reason);

            return $locked;
        });
    }
}
