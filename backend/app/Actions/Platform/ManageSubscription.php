<?php

namespace App\Actions\Platform;

use App\Domain\Organizations\Features;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;

/** 1.38 (A): assinatura de uma barbearia: plano, preço próprio, vencimento e prazo extra. */
final class ManageSubscription
{
    /**
     * @param  array<string, mixed>  $data  validado pelo controller: plan_id, price_cents?, billing_day, starts_on (Y-m-d), grace_until?, notes?
     */
    public function save(User $actor, Organization $organization, array $data): Subscription
    {
        DeleteOrganization::assertOpen($organization);
        if ($organization->demo) {
            throw new BusinessRuleException('demo_not_billable', 'Barbearia de demonstração não tem plano nem cobrança.', 409);
        }

        return Tenancy::centralDb()->transaction(function () use ($actor, $organization, $data) {
            $plan = Plan::query()->whereKey((string) $data['plan_id'])->firstOrFail();
            $current = Subscription::query()->where('organization_id', $organization->id)->lockForUpdate()->first();
            if (! $plan->active && $current?->plan_id !== $plan->id) {
                throw new BusinessRuleException('plan_inactive', 'Este plano está desativado. Escolha um plano ativo.', 422, ['plan_id' => ['Plano desativado.']]);
            }
            $subscription = $current ?? new Subscription(['organization_id' => $organization->id]);
            $subscription->fill([
                'plan_id' => $plan->id,
                'price_cents' => isset($data['price_cents']) ? (int) $data['price_cents'] : null,
                'billing_day' => (int) $data['billing_day'],
                'starts_on' => CarbonImmutable::parse((string) $data['starts_on'])->startOfMonth()->toDateString(),
                'grace_until' => isset($data['grace_until']) ? (string) $data['grace_until'] : null,
                'notes' => is_string($data['notes'] ?? null) && trim($data['notes']) !== '' ? trim($data['notes']) : null,
            ])->save();
            $this->applyLimits($organization->id, $plan);
            PlatformAdmin::audit($actor, 'platform.subscription_saved', $organization->id, [
                'plano' => $plan->name, 'preco_proprio_centavos' => $subscription->price_cents, 'vencimento_dia' => $subscription->billing_day,
                'inicio' => $subscription->starts_on->toDateString(), 'prazo_extra' => $subscription->grace_until?->toDateString(),
            ]);

            return $subscription->load('plan');
        });
    }

    /** A3: limites do plano copiados para a barbearia (unidades e personalização). */
    public function applyLimits(string $organizationId, Plan $plan): void
    {
        $org = Organization::query()->lockForUpdate()->findOrFail($organizationId);
        $features = $org->features ?? [];
        $features[Features::CUSTOMIZATION] = $plan->includes_customization;
        $org->forceFill(['unit_limit' => $plan->max_units, 'features' => $features])->save();
    }
}
