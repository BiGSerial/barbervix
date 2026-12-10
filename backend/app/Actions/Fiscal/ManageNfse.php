<?php

namespace App\Actions\Fiscal;

use App\Audit\AuditLogger;
use App\Domain\Fiscal\Nfse\DpsBuilder;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Exceptions\BusinessRuleException;
use App\Models\FiscalEntity;
use App\Models\NfseDocument;
use App\Models\NfseProfile;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Support\Fiscal\TaxId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * NFS-e Nacional, 1.32a: perfil, prontidão e rascunho da DPS de uma comanda paga. O rascunho é XML
 * validado no XSD oficial, numerado em sequência própria (nunca reutilizada), **sem assinatura e
 * sem transmissão**: não é nota fiscal.
 */
final class ManageNfse
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function profile(FiscalEntity $entity): NfseProfile
    {
        return NfseProfile::query()->where('fiscal_entity_id', $entity->id)->first() ?? new NfseProfile(['fiscal_entity_id' => $entity->id]);
    }

    /** @return list<array{code: string, message: string}> o que falta para preparar rascunhos */
    public static function missing(FiscalEntity $entity, NfseProfile $p): array
    {
        $m = [];
        $add = function (string $code, string $message) use (&$m) {
            $m[] = ['code' => $code, 'message' => $message];
        };
        if (! preg_match('/^[0-9]{7}$/', (string) $entity->city_ibge)) {
            $add('city_ibge', 'Código IBGE do município da empresa (7 dígitos), no cadastro da empresa.');
        }
        if (! preg_match('/^[0-9A-Z]{14}$/', strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $entity->cnpj)))) {
            $add('cnpj', 'CNPJ da empresa.');
        }
        if ($p->series === null) {
            $add('series', 'Série da DPS (combine com o contador uma série que não colida com outro emissor).');
        }
        if ($p->op_simp_nac === null) {
            $add('op_simp_nac', 'Situação perante o Simples Nacional.');
        }
        if ($p->national_service_code === null) {
            $add('national_service_code', 'Código de tributação nacional do serviço (cTribNac), definido com o contador.');
        }
        if (! NfseSchema::installed()) {
            $add('schema', 'Esquemas oficiais (XSD 1.02) não instalados no servidor.');
        }

        return $m;
    }

    /** @param  array<string, mixed>  $data */
    public function saveProfile(FiscalEntity $entity, array $data): NfseProfile
    {
        return DB::transaction(function () use ($entity, $data) {
            $p = self::profile($entity);
            $old = $p->exists ? $p->only(array_keys($data)) : null;
            if (($data['op_simp_nac'] ?? $p->op_simp_nac) !== '3') {
                $data['reg_ap_trib_sn'] = null;
            }
            $p->fill($data + ['environment' => 'homologation']);
            $p->updated_by = (string) auth()->id();
            $p->save();
            $this->audit->record('nfse.profile_saved', $p, $old, $p->only(array_keys($data)));

            return $p;
        });
    }

    /**
     * Valores da comanda para a DPS: só serviços; ajuste da comanda só sem produtos (sem rateio inventado).
     *
     * @return array{service_cents: int, discount_cents: int, names: string}
     */
    public static function amounts(Tab $tab): array
    {
        $items = $tab->items;
        $services = $items->where('kind', TabItem::SERVICE)->reject(fn (TabItem $i) => $i->courtesy);
        if ($services->isEmpty()) {
            throw new BusinessRuleException('nfse_no_services', 'A comanda não tem serviços cobrados.', 422);
        }
        $hasProducts = $items->contains(fn (TabItem $i) => $i->kind === TabItem::PRODUCT);
        if ($hasProducts && ($tab->discount_cents > 0 || $tab->surcharge_cents > 0)) {
            throw new BusinessRuleException('nfse_allocation_required', 'A comanda tem produtos e desconto/acréscimo geral: a divisão entre serviço e produto precisa ser definida com o contador.', 422);
        }
        $gross = (int) $services->sum(fn (TabItem $i) => $i->price_cents * $i->quantity) + ($hasProducts ? 0 : $tab->surcharge_cents);
        $discount = (int) $services->sum('discount_cents') + ($hasProducts ? 0 : $tab->discount_cents);
        if ($discount >= $gross) {
            throw new BusinessRuleException('nfse_zero_value', 'O valor do serviço ficou zerado.', 422);
        }
        $names = $services->pluck('name')->unique()->implode(', ');

        return ['service_cents' => $gross, 'discount_cents' => $discount, 'names' => $names];
    }

    public function prepare(Tab $tab): NfseDocument
    {
        if ($tab->status !== Tab::PAID) {
            throw new BusinessRuleException('nfse_tab_not_paid', 'Só comandas pagas.', 409);
        }
        $unit = Unit::query()->whereKey($tab->unit_id)->firstOrFail();
        $entityId = $unit->getAttributes()['fiscal_entity_id'] ?? null;
        $entity = $entityId !== null ? FiscalEntity::query()->whereKey($entityId)->first() : null;
        if ($entity === null) {
            throw new BusinessRuleException('fiscal_profile_incomplete', 'A unidade não está ligada a uma empresa (CNPJ).', 422);
        }
        $profile = self::profile($entity);
        $missing = self::missing($entity, $profile);
        if (! $profile->exists || $missing !== []) {
            throw new BusinessRuleException('fiscal_profile_incomplete', 'Configuração fiscal incompleta.', 422, null, ['missing' => $missing]);
        }
        if ($profile->environment !== 'homologation') {
            throw new BusinessRuleException('fiscal_environment_mismatch', 'Produção não está habilitada nesta versão.', 409);
        }
        $amounts = self::amounts($tab->loadMissing('items'));
        $taker = null;
        $tt = $tab->taxTaker;
        if ($tt !== null && $tt->tax_id !== null && $tt->tax_id_type !== null) {
            $taker = ['type' => $tt->tax_id_type === TaxId::CNPJ ? 'cnpj' : 'cpf', 'tax_id' => strtoupper($tt->tax_id), 'name' => $tt->name];
        }
        $description = trim(($profile->service_description ? $profile->service_description.': ' : '').$amounts['names']);

        return DB::transaction(function () use ($tab, $unit, $entity, $profile, $amounts, $description, $taker) {
            if (NfseDocument::query()->where('tab_id', $tab->id)->where('status', NfseDocument::PREPARED)->lockForUpdate()->exists()) {
                throw new BusinessRuleException('fiscal_document_duplicate', 'Esta comanda já tem rascunho de DPS.', 409);
            }
            $series = (string) $profile->series;
            $number = (int) DB::selectOne(
                'INSERT INTO nfse_dps_sequences (id, organization_id, fiscal_entity_id, environment, series, last_number, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 1, now(), now())
                 ON CONFLICT (fiscal_entity_id, environment, series) DO UPDATE SET last_number = nfse_dps_sequences.last_number + 1, updated_at = now()
                 RETURNING last_number',
                [(string) Str::uuid7(), $entity->organization_id, $entity->id, $profile->environment, $series]
            )->last_number;
            $built = DpsBuilder::build($entity, $profile, $series, $number, [
                'service_cents' => $amounts['service_cents'], 'discount_cents' => $amounts['discount_cents'], 'description' => $description,
                'competence' => $tab->business_date->format('Y-m-d'), 'issued_at' => CarbonImmutable::now()->setTimezone($unit->timezone)->startOfSecond(), 'taker' => $taker,
            ]);
            $errors = NfseSchema::validate($built['xml']);
            if ($errors !== []) {
                // número consumido não volta: a transação desfaz, e nada foi transmitido
                throw new BusinessRuleException('fiscal_schema_invalid', 'A DPS não passou na validação do XSD oficial.', 422, null, ['errors' => $errors]);
            }
            $doc = new NfseDocument([
                'fiscal_entity_id' => $entity->id, 'unit_id' => $unit->id, 'tab_id' => $tab->id, 'environment' => $profile->environment,
                'series' => $series, 'number' => $number, 'dps_id' => $built['dps_id'], 'competence' => $tab->business_date->format('Y-m-d'),
                'status' => NfseDocument::PREPARED, 'service_cents' => $amounts['service_cents'], 'discount_cents' => $amounts['discount_cents'],
                'schema_version' => (string) config('fiscal.nfse.schema_version'), 'xml' => $built['xml'], 'xml_sha256' => hash('sha256', $built['xml']),
                'prepared_by' => auth()->id(),
            ]);
            $doc->save();
            $this->audit->record('nfse.dps_prepared', $doc, null, ['dps_id' => $doc->dps_id, 'tab' => $tab->number, 'service_cents' => $doc->service_cents, 'has_taker' => $taker !== null], $unit->id);

            return $doc;
        });
    }

    public function discard(NfseDocument $doc, string $reason): NfseDocument
    {
        return DB::transaction(function () use ($doc, $reason) {
            $locked = NfseDocument::query()->whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== NfseDocument::PREPARED) {
                throw new BusinessRuleException('invalid_transition', 'Rascunho já descartado.', 409);
            }
            $locked->forceFill(['status' => NfseDocument::DISCARDED, 'discard_reason' => $reason, 'discarded_by' => auth()->id(), 'discarded_at' => now()])->save();
            $this->audit->record('nfse.dps_discarded', $locked, ['status' => NfseDocument::PREPARED], ['status' => NfseDocument::DISCARDED, 'reason' => $reason], $locked->unit_id);

            return $locked;
        });
    }
}
