<?php

namespace App\Domain\Ledger;

use App\Models\FinancialAccount;
use App\Models\PaymentMethod;
use App\Models\Unit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Contas financeiras padrão (1.24b): a gaveta de cada unidade existe sempre. */
final class FinancialAccounts
{
    public static function drawer(Unit $unit): FinancialAccount
    {
        $query = fn () => FinancialAccount::query()->withoutGlobalScope('organization')->where('organization_id', $unit->organization_id)->where('unit_id', $unit->id)->where('kind', 'cash_drawer');
        $found = $query()->first();
        if ($found !== null) {
            return $found;
        }
        try {
            return DB::transaction(fn () => tap((new FinancialAccount)->forceFill([
                'organization_id' => $unit->organization_id, 'unit_id' => $unit->id, 'fiscal_entity_id' => $unit->fiscal_entity_id,
                'kind' => 'cash_drawer', 'name' => mb_substr('Gaveta · '.$unit->name, 0, 60),
            ]))->save());
        } catch (UniqueConstraintViolationException) {
            return $query()->firstOrFail();
        }
    }

    /** Conta externa onde cai cada forma: dinheiro na gaveta; demais, a configurada na forma (ou não informada). */
    public static function forMethod(Unit $unit, ?PaymentMethod $method, string $kind): ?string
    {
        return $kind === 'cash' ? self::drawer($unit)->id : $method?->financial_account_id;
    }
}
