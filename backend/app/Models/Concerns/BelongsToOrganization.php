<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Isolamento por organização no servidor (não só na interface).
 *
 * - Toda consulta é filtrada pela organização do contexto.
 * - Sem contexto, a consulta lança exceção (falha fechada).
 * - Ao criar, organization_id vem do contexto; tentar gravar outra organização falha.
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $builder): void {
            $context = app(TenantContext::class);

            if ($context->bypassed()) {
                return;
            }

            if (! $context->has()) {
                throw new LogicException(static::class.' consultado sem contexto de organização.');
            }

            $builder->where($builder->getModel()->qualifyColumn('organization_id'), $context->organizationId());
        });

        static::creating(function ($model): void {
            $context = app(TenantContext::class);

            if ($context->bypassed()) {
                return; // código de sistema define organization_id explicitamente (ou nulo, p/ registros de plataforma)
            }

            if (! $context->has()) {
                throw new LogicException(static::class.' criado sem contexto de organização.');
            }

            if ($model->organization_id && $model->organization_id !== $context->organizationId()) {
                throw new LogicException('Tentativa de gravar registro em outra organização.');
            }

            $model->organization_id = $context->organizationId();
        });

        static::updating(function ($model): void {
            if ($model->isDirty('organization_id')) {
                throw new LogicException('organization_id não pode ser alterado.');
            }
        });
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
