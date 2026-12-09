<?php

namespace App\Actions\Finance;

use App\Audit\AuditLogger;
use App\Domain\Finance\FinanceCategory;
use App\Domain\Finance\RecurringGenerator;
use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\RecurringEntry;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Gastos fixos e salário (F10, F11, F15). Permissão checada no controller (FinanceAccess). */
final class ManageRecurring
{
    public const MAX_MONTHS_BACK = 12;

    public function __construct(private readonly AuditLogger $audit, private readonly RecurringGenerator $generator) {}

    /** @param  array<string, mixed>  $data */
    public function create(Unit $unit, array $data, User $actor): RecurringEntry
    {
        $category = FinanceCategory::from((string) $data['category']);
        $starts = $this->start($unit, (string) $data['starts_on']);
        $ends = empty($data['ends_on']) ? null : ManageBills::month((string) $data['ends_on']);
        if ($ends !== null && $ends < $starts) {
            throw new BusinessRuleException('invalid_period', 'O último mês precisa ser depois do primeiro.', 422, ['ends_on' => ['Mês inválido.']]);
        }
        $membership = $this->membership($unit, $category, $data['membership_id'] ?? null);

        $entry = DB::transaction(function () use ($unit, $data, $actor, $category, $starts, $ends, $membership) {
            $entry = RecurringEntry::create([
                'unit_id' => $unit->id, 'direction' => $category->direction(), 'category' => $category->value,
                'description' => trim((string) preg_replace('/\s+/u', ' ', (string) $data['description'])),
                'amount_cents' => (int) $data['amount_cents'], 'due_day' => (int) $data['due_day'],
                'starts_on' => $starts, 'ends_on' => $ends, 'membership_id' => $membership?->id, 'active' => true, 'created_by' => $actor->id,
            ]);
            $this->audit->record('recurring.created', $entry, null, self::auditView($entry), $unit->id);

            return $entry;
        });
        $this->generator->generate([$unit->id]);

        return $entry;
    }

    /**
     * F11: valor e dia valem para as contas ainda não geradas; desativar para de gerar.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(RecurringEntry $entry, array $data): RecurringEntry
    {
        $entry = DB::transaction(function () use ($entry, $data) {
            /** @var RecurringEntry $locked */
            $locked = RecurringEntry::query()->with('unit')->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $before = self::auditView($locked);
            foreach (['amount_cents', 'due_day'] as $k) {
                if (isset($data[$k])) {
                    $locked->{$k} = (int) $data[$k];
                }
            }
            if (isset($data['description'])) {
                $locked->description = trim((string) preg_replace('/\s+/u', ' ', (string) $data['description']));
            }
            if (array_key_exists('ends_on', $data)) {
                $ends = empty($data['ends_on']) ? null : ManageBills::month((string) $data['ends_on']);
                if ($ends !== null && $ends < $locked->starts_on->toDateString()) {
                    throw new BusinessRuleException('invalid_period', 'O último mês precisa ser depois do primeiro.', 422, ['ends_on' => ['Mês inválido.']]);
                }
                $locked->ends_on = $ends === null ? null : Carbon::parse($ends);
            }
            if (isset($data['active'])) {
                $locked->active = (bool) $data['active'];
            }
            $locked->save();
            $this->audit->record('recurring.updated', $locked, $before, self::auditView($locked), $locked->unit_id);

            return $locked;
        });
        $this->generator->generate([$entry->unit_id]);

        return $entry;
    }

    private function start(Unit $unit, string $yearMonth): string
    {
        $start = ManageBills::month($yearMonth);
        $limit = CarbonImmutable::now()->setTimezone($unit->timezone)->startOfMonth()->subMonths(self::MAX_MONTHS_BACK)->toDateString();
        if ($start < $limit) {
            throw new BusinessRuleException('start_too_old', 'O primeiro mês pode ser no máximo '.self::MAX_MONTHS_BACK.' meses atrás.', 422, ['starts_on' => ['Mês muito antigo.']]);
        }

        return $start;
    }

    /** F15: salário só em Pessoal e para quem acessa a unidade. */
    private function membership(Unit $unit, FinanceCategory $category, mixed $id): ?Membership
    {
        if (empty($id)) {
            return null;
        }
        $membership = $category === FinanceCategory::Staff ? Membership::query()->with('units')->whereKey((string) $id)->first() : null;
        if ($membership === null || ! $membership->canAccessUnit($unit)) {
            throw new BusinessRuleException('member_not_in_unit', 'Escolha uma pessoa ativa da equipe desta unidade (só na categoria Pessoal).', 422, ['membership_id' => ['Pessoa inválida.']]);
        }

        return $membership;
    }

    /** @return array<string, string> */
    private static function auditView(RecurringEntry $entry): array
    {
        return array_filter([
            'description' => $entry->description, 'category' => FinanceCategory::from($entry->category)->label(),
            'amount' => $entry->membership_id === null ? Money::format($entry->amount_cents) : null, // salário fora da auditoria (LGPD)
            'due_day' => 'dia '.$entry->due_day, 'starts_on' => $entry->starts_on->format('m/Y'),
            'ends_on' => $entry->ends_on?->format('m/Y'), 'active' => $entry->active ? 'Ativo' : 'Desativado',
        ]);
    }
}
