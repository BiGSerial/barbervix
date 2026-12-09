<?php

namespace App\Actions\Products;

use App\Audit\AuditLogger;
use App\Domain\Products\Pricing;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/** Regras de preço da barbearia (R9). Não reajusta preços sozinho (R7). */
final class UpdatePricingPolicy
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{default_markup_percent?: int, rounding?: string, staff_rule?: string, staff_markup_percent?: int}  $data */
    public function __invoke(Organization $org, array $data): void
    {
        Tenancy::centralDb()->transaction(fn () => DB::transaction(function () use ($org, $data) {
            /** @var Organization $locked */
            $locked = Organization::query()->whereKey($org->id)->lockForUpdate()->firstOrFail();
            $before = Pricing::policy($locked);
            $after = array_intersect_key($data, Pricing::DEFAULTS) + $before;
            $old = array_diff_assoc($before, $after);
            if ($old === []) {
                return;
            }
            $locked->forceFill(['pricing' => $after])->save();
            $org->setRawAttributes($locked->getAttributes(), true);
            $this->audit->record('pricing.updated', $locked, $old, array_intersect_key($after, $old));
        }));
    }
}
