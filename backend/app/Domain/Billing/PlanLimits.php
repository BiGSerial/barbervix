<?php

namespace App\Domain\Billing;

use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\Subscription;

/** 1.38 (L2): limite de profissionais ativos do plano. Unidades seguem pela S3 (unit_limit). */
final class PlanLimits
{
    public static function maxProfessionals(string $organizationId): ?int
    {
        return Subscription::query()->with('plan')->where('organization_id', $organizationId)->first()?->plan->max_professionals;
    }

    /** Chamado ao criar ou reativar um profissional, dentro do contexto da barbearia. */
    public static function assertCanAddProfessional(string $organizationId, ?string $exceptId = null): void
    {
        $max = self::maxProfessionals($organizationId);
        if ($max === null) {
            return;
        }
        $active = Professional::query()->where('status', Professional::STATUS_ACTIVE)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))->count();
        if ($active >= $max) {
            throw new BusinessRuleException('professional_limit_reached',
                "O plano da sua barbearia permite até {$max} ".($max === 1 ? 'profissional ativo' : 'profissionais ativos').'. Fale com a BarberVix para ampliar.', 422);
        }
    }
}
