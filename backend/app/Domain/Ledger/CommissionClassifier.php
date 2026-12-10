<?php

namespace App\Domain\Ledger;

use App\Models\CommissionEntry;

/**
 * Natureza do valor devido ao profissional por um atendimento (1.24c): comissão de empregado é
 * custo; cota-parte de profissional-parceiro (Lei 13.352/2016) é dedução do movimento bruto; o
 * vínculo vigente no dia do atendimento decide. Sem vínculo classificado, fica como comissão e o
 * DRE avisa a pendência.
 */
class CommissionClassifier
{
    /** @return array{0: LedgerNature, 1: string} natureza e conta do plano */
    public function classify(CommissionEntry $entry): array
    {
        return [LedgerNature::Commission, 'cost.commissions'];
    }
}
