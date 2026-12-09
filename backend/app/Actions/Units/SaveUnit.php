<?php

namespace App\Actions\Units;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Organization;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Cria ou altera uma unidade da organização do contexto. */
final class SaveUnit
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data  dados já validados (UnitRequest) */
    public function __invoke(?Unit $unit, array $data): Unit
    {
        $data = array_intersect_key($data, array_flip(Unit::EDITABLE));

        return DB::transaction(function () use ($unit, $data) {
            if ($unit === null) {
                $this->assertWithinLimit();
                $this->assertNameAvailable($data['name'], null);
                $unit = Unit::create($data + ['status' => Unit::STATUS_ACTIVE]);
                $this->audit->record('unit.created', $unit, null, $unit->only(Unit::EDITABLE), $unit->id);

                return $unit;
            }

            $unit = Unit::query()->lockForUpdate()->findOrFail($unit->id);

            if (isset($data['name'])) {
                $this->assertNameAvailable($data['name'], $unit->id);
            }

            $before = $unit->getAttributes();
            $unit->fill($data);
            $this->assertCoordinatesComplete($unit);
            $unit->save();

            [$old, $new] = AuditLogger::diff($before, $unit);
            if ($new !== []) {
                $this->audit->record('unit.updated', $unit, $old, $new, $unit->id);
            }

            return $unit;
        });
    }

    /** S3, P7: limite de unidades definido pela Vixforge (vazio = sem limite). Conta todas, ativas ou não. */
    private function assertWithinLimit(): void
    {
        $orgId = $this->context->organizationId();
        // uma criação de cada vez (cópia da linha no banco da barbearia, ou a própria no banco único)
        DB::table('organizations')->where('id', $orgId)->lockForUpdate()->first();
        $limit = Organization::query()->whereKey($orgId)->value('unit_limit');
        if ($limit !== null && Unit::query()->count() >= (int) $limit) {
            throw new BusinessRuleException('unit_limit_reached', "Sua barbearia pode ter até {$limit} ".((int) $limit === 1 ? 'unidade' : 'unidades').'. Fale com a Vixforge para ampliar.', 422);
        }
    }

    private function assertNameAvailable(string $name, ?string $exceptId): void
    {
        $exists = Unit::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();

        if ($exists) {
            throw new BusinessRuleException('unit_name_taken', 'Já existe uma unidade com este nome.', 409);
        }
    }

    private function assertCoordinatesComplete(Unit $unit): void
    {
        if (($unit->latitude === null) !== ($unit->longitude === null)) {
            throw new BusinessRuleException('coordinates_incomplete', 'Informe latitude e longitude juntas.');
        }
    }
}
