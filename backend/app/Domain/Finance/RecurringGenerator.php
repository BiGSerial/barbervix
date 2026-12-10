<?php

namespace App\Domain\Finance;

use App\Domain\Ledger\LedgerPostings;
use App\Models\Bill;
use App\Models\Receivable;
use App\Models\RecurringEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Gera as contas dos gastos fixos até o mês corrente (F10). Idempotente: o índice único
 * (recurring_id, competence) segura duas gerações simultâneas.
 */
final class RecurringGenerator
{
    /** @param  list<string>|null  $unitIds  null = todas */
    public function generate(?array $unitIds = null): int
    {
        $created = 0;
        $entries = RecurringEntry::query()->with('unit')->where('active', true)
            ->when($unitIds !== null, fn ($q) => $q->whereIn('unit_id', $unitIds))->get();
        foreach ($entries as $entry) {
            $current = CarbonImmutable::now()->setTimezone($entry->unit->timezone)->startOfMonth();
            $last = $entry->ends_on !== null && $entry->ends_on->lt($current) ? CarbonImmutable::instance($entry->ends_on) : $current;
            $have = ($entry->direction === 'in' ? Receivable::query() : Bill::query())->where('recurring_id', $entry->id)->pluck('competence')->map(fn ($d) => $d->toDateString())->all();
            for ($month = CarbonImmutable::instance($entry->starts_on); $month->lte($last); $month = $month->addMonth()) {
                if (in_array($month->toDateString(), $have, true)) {
                    continue;
                }
                try {
                    DB::transaction(function () use ($entry, $month) {
                        if ($entry->direction === 'in') {
                            // 1.24 (F28): receita recorrente, como o aluguel de cadeira de um parceiro
                            $receivable = (new Receivable)->forceFill([
                                'organization_id' => $entry->organization_id, 'unit_id' => $entry->unit_id, 'source' => 'manual', 'category' => $entry->category,
                                'status' => Receivable::PENDING, 'description' => $entry->description, 'gross_cents' => $entry->amount_cents, 'fee_cents' => 0,
                                'net_cents' => $entry->amount_cents, 'competence' => $month->toDateString(), 'expected_on' => $month->setDay($entry->due_day)->toDateString(),
                                'recurring_id' => $entry->id,
                            ]);
                            $receivable->save();
                            app(LedgerPostings::class)->receivableRevenue($receivable);

                            return;
                        }
                        $bill = (new Bill)->forceFill([
                            'organization_id' => $entry->organization_id, 'unit_id' => $entry->unit_id, 'category' => $entry->category, 'description' => $entry->description,
                            'amount_cents' => $entry->amount_cents, 'competence' => $month->toDateString(),
                            'due_on' => $month->setDay($entry->due_day)->toDateString(), 'status' => Bill::OPEN,
                            'recurring_id' => $entry->id, 'membership_id' => $entry->membership_id,
                        ]);
                        $bill->save();
                        app(LedgerPostings::class)->billAccrued($bill->setRelation('unit', $entry->unit)); // 1.24b
                    });
                    $created++;
                } catch (UniqueConstraintViolationException) {
                    // outra requisição gerou primeiro
                }
            }
        }

        return $created;
    }
}
