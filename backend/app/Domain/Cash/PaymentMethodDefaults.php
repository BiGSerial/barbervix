<?php

namespace App\Domain\Cash;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Formas de pagamento padrão de toda unidade nova (1.7). Só registro: nenhuma é integrada. */
final class PaymentMethodDefaults
{
    public const KINDS = ['cash' => 'Dinheiro', 'pix' => 'Pix', 'debit' => 'Cartão de débito', 'credit' => 'Cartão de crédito', 'other' => 'Outra'];

    public static function insertFor(string $organizationId, string $unitId): void
    {
        $position = 0;
        foreach (['cash', 'pix', 'debit', 'credit'] as $kind) {
            DB::table('payment_methods')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'unit_id' => $unitId,
                'name' => self::KINDS[$kind], 'kind' => $kind, 'active' => true, 'position' => $position++,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
