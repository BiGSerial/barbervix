<?php

namespace App\Actions\Platform;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Tenancy;

/** 1.38 (PL): planos da BarberVix. Nunca apagados, só desativados (PL4). */
final class ManagePlans
{
    public function __construct(private readonly ManageSubscription $subscriptions) {}

    /** @param  array<string, mixed>  $data  validado pelo controller (nome, preço, limites, personalização, ativo) */
    public function save(User $actor, ?Plan $plan, array $data): Plan
    {
        return Tenancy::centralDb()->transaction(function () use ($actor, $plan, $data) {
            $plan ??= new Plan;
            $before = $plan->exists ? $plan->only(['max_units', 'includes_customization']) : null;
            $plan->fill($data)->save();
            PlatformAdmin::audit($actor, 'platform.plan_saved', null, ['plano' => $plan->name, 'preco_centavos' => $plan->monthly_price_cents, 'ativo' => $plan->active]);
            // A3: limites mudaram => as barbearias neste plano recebem os novos limites.
            if ($before !== null && $before !== $plan->only(['max_units', 'includes_customization'])) {
                Subscription::query()->where('plan_id', $plan->id)->get()->each(fn (Subscription $s) => $this->subscriptions->applyLimits($s->organization_id, $plan));
            }

            return $plan;
        });
    }
}
