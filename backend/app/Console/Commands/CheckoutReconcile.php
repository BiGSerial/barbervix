<?php

namespace App\Console\Commands;

use App\Actions\Checkout\ManageCheckout;
use App\Models\CheckoutAttempt;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Conciliação das cobranças externas (1.33c): consulta na operadora tudo o que está em andamento
 * (perda de webhook, queda de rede, ordem criada sem resposta), expira filas e libera maquininhas.
 */
final class CheckoutReconcile extends Command
{
    protected $signature = 'barbervix:checkout-reconcile';

    protected $description = 'Consulta cobranças externas em andamento e aplica a situação confirmada pela operadora.';

    public function handle(TenantContext $context): int
    {
        $count = 0;
        Tenancy::each(function () use ($context, &$count) {
            $open = $context->withoutTenancy(fn () => CheckoutAttempt::query()->whereIn('status', CheckoutAttempt::OPEN)
                ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subSeconds(30)))
                ->orderBy('created_at')->limit(200)->get(['id', 'organization_id', 'unit_id']));
            $orgs = $context->withoutTenancy(fn () => Organization::query()->whereIn('id', $open->pluck('organization_id')->unique())->get()->keyBy('id'));
            foreach ($open as $row) {
                $org = $orgs[$row->organization_id] ?? null;
                if ($org === null) {
                    continue;
                }
                $context->asOrganization($org, function () use ($row) {
                    $attempt = CheckoutAttempt::query()->whereKey($row->id)->first();
                    if ($attempt !== null) {
                        app(ManageCheckout::class)->refresh($attempt);
                        app(ManageCheckout::class)->advance($attempt->unit_id);
                    }
                });
                $count++;
            }
        });
        $this->info("{$count} cobrança(s) consultada(s).");

        return self::SUCCESS;
    }
}
