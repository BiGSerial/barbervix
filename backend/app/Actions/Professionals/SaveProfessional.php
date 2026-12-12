<?php

namespace App\Actions\Professionals;

use App\Audit\AuditLogger;
use App\Domain\Billing\PlanLimits;
use App\Domain\Counterparties\CounterpartyLinks;
use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Cria/altera profissional, unidades onde atende e serviços que faz. Regras P1–P4. */
final class SaveProfessional
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /** @param  array<string, mixed>  $data  validado por ProfessionalRequest */
    public function __invoke(?Professional $professional, array $data): Professional
    {
        return DB::transaction(function () use ($professional, $data) {
            if (isset($data['display_name'])) {
                $data['display_name'] = trim((string) $data['display_name']);
                $this->assertNameAvailable($data['display_name'], $professional?->id);
            }
            if (array_key_exists('membership_id', $data) && $data['membership_id'] !== null) {
                $this->assertMembershipLinkable($data['membership_id'], $professional?->id);
            }

            $creating = $professional === null;
            if (! $creating && ! $this->canManage($professional)) {
                throw new BusinessRuleException('professional_out_of_scope', 'Este profissional atende em unidades fora do seu acesso.', 403);
            }

            $before = $creating ? null : $this->snapshot(Professional::query()->lockForUpdate()->findOrFail($professional->id));
            // 1.38 (L2): criar ou reativar conta no limite de profissionais ativos do plano.
            $activating = ($data['status'] ?? ($creating ? Professional::STATUS_ACTIVE : null)) === Professional::STATUS_ACTIVE
                && ($creating || $professional->status !== Professional::STATUS_ACTIVE);
            if ($activating) {
                PlanLimits::assertCanAddProfessional($this->context->organizationId(), $professional?->id);
            }
            $professional ??= new Professional;
            $professional->fill(array_intersect_key($data, array_flip(['display_name', 'membership_id', 'status'])));
            $professional->save();
            if ($creating || $professional->wasChanged('status')) {
                CounterpartyLinks::syncProfessional($professional);
            }

            if (isset($data['unit_ids'])) {
                $this->syncUnits($professional, $data['unit_ids']);
            } elseif ($creating) {
                throw new BusinessRuleException('units_required', 'Escolha ao menos uma unidade onde o profissional atende.');
            }
            if (isset($data['services'])) {
                $this->syncServices($professional, $data['services']);
            }

            $after = $this->snapshot($professional);
            if ($before === null) {
                $this->audit->record('professional.created', $professional, null, $after);
            } else {
                $old = array_diff_assoc(array_map('json_encode', $before), array_map('json_encode', $after));
                if ($old !== []) {
                    $keys = array_keys($old);
                    $this->audit->record(
                        'professional.updated',
                        $professional,
                        array_intersect_key($before, array_flip($keys)),
                        array_intersect_key($after, array_flip($keys)),
                    );
                }
            }

            return $professional->load(['units', 'services', 'membership.user']);
        });
    }

    /** Quem tem acesso restrito só altera profissionais que atendem em unidades que ele acessa. */
    public function canManage(Professional $professional): bool
    {
        $accessible = $this->context->accessibleUnitIds();
        if ($accessible === null) {
            return true;
        }
        $units = $professional->units()->pluck('units.id')->all();

        return $units === [] || array_intersect($units, $accessible) !== [];
    }

    /** @param  list<string>  $unitIds */
    private function syncUnits(Professional $professional, array $unitIds): void
    {
        $accessible = $this->context->accessibleUnitIds();
        $wanted = [];
        foreach (array_unique($unitIds) as $id) {
            $unit = $this->context->accessibleUnit($id)
                ?? throw new BusinessRuleException('unit_not_found', 'Unidade não encontrada ou fora do seu acesso.');
            if ($unit->status !== Unit::STATUS_ACTIVE) {
                throw new BusinessRuleException('unit_inactive', "A unidade {$unit->name} está desativada.");
            }
            $wanted[] = $unit->id;
        }

        $kept = $accessible === null ? [] : array_values(array_diff($professional->units()->pluck('units.id')->all(), $accessible));
        $final = array_values(array_unique([...$kept, ...$wanted]));
        if ($final === []) {
            throw new BusinessRuleException('units_required', 'Escolha ao menos uma unidade onde o profissional atende.');
        }
        $professional->units()->sync($final);
    }

    /** @param  list<array{service_id: string, duration_min: int|null}>  $services */
    private function syncServices(Professional $professional, array $services): void
    {
        $rows = [];
        foreach ($services as $row) {
            $service = Service::query()->find($row['service_id'])
                ?? throw new BusinessRuleException('service_not_found', 'Serviço não encontrado.');
            $rows[$service->id] = ['duration_min' => $row['duration_min']];
        }
        $professional->services()->sync($rows);
    }

    private function assertNameAvailable(string $name, ?string $ignoreId): void
    {
        $exists = Professional::query()
            ->whereRaw('lower(display_name) = lower(?)', [$name])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($exists) {
            throw new BusinessRuleException('professional_name_taken', 'Já existe um profissional com esse nome. Use um nome que diferencie (ex.: "João S.").', 409);
        }
    }

    private function assertMembershipLinkable(string $membershipId, ?string $ignoreId): void
    {
        $membership = Membership::query()->find($membershipId);
        if (! $membership || $membership->status !== Membership::STATUS_ACTIVE) {
            throw new BusinessRuleException('membership_not_found', 'Pessoa da equipe não encontrada ou sem acesso ativo.');
        }
        $taken = Professional::query()->where('membership_id', $membershipId)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($taken) {
            throw new BusinessRuleException('membership_taken', 'Essa pessoa já está vinculada a outro profissional.', 409);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Professional $p): array
    {
        return [
            'display_name' => $p->display_name,
            'status' => $p->status,
            'membership_id' => $p->membership_id,
            'units' => $p->units()->orderBy('name')->pluck('name')->all(),
            'services' => $p->services()->orderBy('name')->get()
                ->map(function (Service $s) {
                    /** @var object{duration_min: int|null} $pivot */
                    $pivot = $s->getRelation('pivot');

                    return $s->name.($pivot->duration_min ? " ({$pivot->duration_min} min)" : '');
                })->all(),
        ];
    }
}
