<?php

namespace App\Domain\Ledger;

use App\Domain\Contracts\ContractKind;
use App\Models\CommissionEntry;

/**
 * Natureza do valor devido ao profissional por um atendimento (1.24c), pelo vínculo vigente no dia
 * (snapshot gravado na comissão):
 *
 * - empregado ou sem vínculo/pendente: comissão (custo);
 * - profissional-parceiro com homologação informada: cota-parte (dedução do movimento bruto);
 *   sem homologação informada: fica como comissão e o DRE aponta a pendência — a cota-parte só é
 *   tratada como receita de terceiro quando a parceria está regular (Lei 13.352/2016) e o contador valida;
 * - locatário de cadeira: valor do locatário (dedução);
 * - prestador: repasse ao prestador (custo);
 * - sócio que atende: remuneração do sócio (despesa).
 */
class CommissionClassifier
{
    /** @return array{0: LedgerNature, 1: string} natureza e conta do plano */
    public function classify(CommissionEntry $entry): array
    {
        $kind = ContractKind::tryFrom((string) $entry->contract_kind) ?? ContractKind::Pending;

        return match ($kind) {
            ContractKind::Partner => $entry->contract_regular === true ? [LedgerNature::PartnerShare, 'deduction.partner_share'] : [LedgerNature::Commission, 'cost.commissions'],
            ContractKind::ChairRenter => [LedgerNature::PartnerShare, 'deduction.chair_renter_share'],
            ContractKind::ServiceProvider => [LedgerNature::Commission, 'cost.provider_commissions'],
            ContractKind::OwnerPartner => [LedgerNature::Commission, 'expense.partner_remuneration'],
            default => [LedgerNature::Commission, 'cost.commissions'],
        };
    }
}
