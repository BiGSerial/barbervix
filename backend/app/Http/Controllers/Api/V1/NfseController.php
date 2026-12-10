<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fiscal\ManageNfse;
use App\Domain\Access\Permission;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\FiscalEntity;
use App\Models\NfseDocument;
use App\Models\NfseProfile;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** NFS-e Nacional, 1.32a: configuração, rascunhos de DPS validados no XSD; sem transmissão. */
final class NfseController extends Controller
{
    public const TRANSMISSION_NOTICE = 'Rascunho validado no XSD oficial 1.02, sem assinatura e não transmitido. Não é nota fiscal. A emissão depende de certificado ICP-Brasil, autorização do emitente e homologação na Produção Restrita.';

    public function __construct(private readonly TenantContext $context) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::NfseView);
        $data = $request->validate(['fiscal_entity_id' => ['required', 'uuid'], 'month' => ['required', 'date_format:Y-m']]);
        $entity = $this->entity($data['fiscal_entity_id']);
        $profile = ManageNfse::profile($entity);
        $units = $this->units($entity);
        $from = CarbonImmutable::createFromFormat('!Y-m', $data['month'])->startOfMonth();
        $docs = NfseDocument::query()->with(['tab'])->where('fiscal_entity_id', $entity->id)->whereIn('unit_id', $units->pluck('id'))
            ->whereBetween('competence', [$from->toDateString(), $from->endOfMonth()->toDateString()])->orderByDesc('number')->get();
        $active = NfseDocument::query()->whereIn('unit_id', $units->pluck('id'))->where('status', NfseDocument::PREPARED)->pluck('tab_id')->all();
        $candidates = Tab::query()->with('items')->whereIn('unit_id', $units->pluck('id'))->where('status', Tab::PAID)
            ->whereBetween('business_date', [$from->toDateString(), $from->endOfMonth()->toDateString()])->whereNotIn('id', $active)
            ->orderByDesc('business_date')->orderByDesc('number')->limit(100)->get()
            ->map(function (Tab $t) {
                try {
                    $a = ManageNfse::amounts($t);

                    return ['tab_id' => $t->id, 'number' => $t->number, 'date' => $t->business_date->format('d/m/Y'), 'services' => $a['names'],
                        'service_cents' => $a['service_cents'] - $a['discount_cents'], 'blocked' => null];
                } catch (BusinessRuleException $e) {
                    return $e->errorCode === 'nfse_no_services' ? null : ['tab_id' => $t->id, 'number' => $t->number, 'date' => $t->business_date->format('d/m/Y'),
                        'services' => '', 'service_cents' => 0, 'blocked' => $e->getMessage()];
                }
            })->filter()->values();
        $manage = $this->context->can(Permission::NfseManage);

        return response()->json(['data' => [
            'entity' => ['id' => $entity->id, 'label' => $entity->label(), 'cnpj' => $entity->formattedCnpj(), 'city_ibge' => $entity->city_ibge],
            'profile' => $profile->only(['environment', 'series', 'op_simp_nac', 'reg_ap_trib_sn', 'reg_esp_trib', 'national_service_code', 'municipal_service_code',
                'service_description', 'trib_issqn', 'ret_issqn', 'iss_rate_bp']) + ['configured' => $profile->exists],
            'missing' => ManageNfse::missing($entity, $profile),
            'documents' => $docs->map(fn (NfseDocument $d) => [
                'id' => $d->id, 'number' => $d->number, 'series' => $d->series, 'dps_id' => $d->dps_id, 'status' => $d->status,
                'status_label' => $d->status === NfseDocument::PREPARED ? 'Rascunho validado (não transmitido)' : 'Descartado',
                'tab_number' => $d->tab->number, 'competence' => $d->competence->format('d/m/Y'), 'service_cents' => $d->service_cents, 'discount_cents' => $d->discount_cents,
                'xml_sha256' => $d->xml_sha256, 'discard_reason' => $d->discard_reason, 'download_url' => "/api/v1/organizations/{$d->organization_id}/fiscal/nfse/documents/{$d->id}/xml",
                'allowed_actions' => $manage && $d->status === NfseDocument::PREPARED ? ['discard', 'download'] : ['download'],
            ])->values(),
            'candidates' => $manage ? $candidates : [],
            'transmission' => ['available' => false, 'notice' => self::TRANSMISSION_NOTICE],
        ], 'meta' => [
            'schema' => ['version' => config('fiscal.nfse.schema_version'), 'installed' => NfseSchema::installed()],
            'options' => ['op_simp_nac' => NfseProfile::OP_SIMP_NAC, 'reg_ap_trib_sn' => NfseProfile::REG_AP_TRIB_SN, 'reg_esp_trib' => NfseProfile::REG_ESP_TRIB,
                'trib_issqn' => NfseProfile::TRIB_ISSQN, 'ret_issqn' => NfseProfile::RET_ISSQN],
            'can_configure' => $this->context->can(Permission::FiscalManage), 'can_prepare' => $manage,
        ]]);
    }

    public function saveProfile(Request $request, ManageNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::FiscalManage);
        $data = $request->validate([
            'fiscal_entity_id' => ['required', 'uuid'],
            'series' => ['required', 'regex:/^([0-9]{1,4}|[0-8][0-9]{4})$/'],
            'op_simp_nac' => ['required', Rule::in(array_keys(NfseProfile::OP_SIMP_NAC))],
            'reg_ap_trib_sn' => ['nullable', Rule::in(array_keys(NfseProfile::REG_AP_TRIB_SN))],
            'reg_esp_trib' => ['required', Rule::in(array_keys(NfseProfile::REG_ESP_TRIB))],
            'national_service_code' => ['required', 'regex:/^[0-9]{6}$/'],
            'municipal_service_code' => ['nullable', 'regex:/^[0-9]{3}$/'],
            'service_description' => ['nullable', 'string', 'max:200'],
            'trib_issqn' => ['required', Rule::in(array_keys(NfseProfile::TRIB_ISSQN))],
            'ret_issqn' => ['required', Rule::in(array_keys(NfseProfile::RET_ISSQN))],
            'iss_rate_bp' => ['nullable', 'integer', 'min:0', 'max:999'], // TSDec1V2: até 9,99
        ]);
        $entity = $this->entity($data['fiscal_entity_id']);
        unset($data['fiscal_entity_id']);
        foreach (['op_simp_nac', 'reg_ap_trib_sn', 'reg_esp_trib', 'trib_issqn', 'ret_issqn'] as $k) {
            $data[$k] = isset($data[$k]) ? (string) $data[$k] : null;
        }
        $nfse->saveProfile($entity, $data);

        return response()->json(['data' => ['saved' => true]]);
    }

    public function prepare(Request $request, ManageNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::NfseManage);
        $data = $request->validate(['tab_id' => ['required', 'uuid']]);
        $tab = Tab::query()->whereKey($data['tab_id'])->first();
        if ($tab === null || $this->context->accessibleUnit($tab->unit_id) === null) {
            throw new NotFoundHttpException;
        }
        $doc = $nfse->prepare($tab);

        return response()->json(['data' => ['id' => $doc->id, 'dps_id' => $doc->dps_id, 'number' => $doc->number, 'notice' => self::TRANSMISSION_NOTICE]], 201);
    }

    public function xml(string $document): Response
    {
        $this->authorizePermission(Permission::NfseView);
        $doc = $this->document($document);

        return response($doc->xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="rascunho-dps-'.$doc->series.'-'.$doc->number.'-nao-transmitido.xml"',
        ]);
    }

    public function discard(Request $request, string $document, ManageNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::NfseManage);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $nfse->discard($this->document($document), $data['reason']);

        return response()->json(['data' => ['discarded' => true]]);
    }

    private function entity(string $id): FiscalEntity
    {
        $entity = FiscalEntity::query()->whereKey($id)->first();
        if ($entity === null || $this->units($entity)->isEmpty()) {
            throw new NotFoundHttpException;
        }

        return $entity;
    }

    /** @return Collection<int, Unit> unidades da empresa que a pessoa acessa */
    private function units(FiscalEntity $entity): Collection
    {
        $accessible = $this->context->accessibleUnitIds();

        return Unit::query()->where('fiscal_entity_id', $entity->id)->get()
            ->filter(fn (Unit $u) => $accessible === null || in_array($u->id, $accessible, true))->values();
    }

    private function document(string $id): NfseDocument
    {
        $doc = NfseDocument::query()->whereKey($id)->first();
        if ($doc === null || $this->context->accessibleUnit($doc->unit_id) === null) {
            throw new NotFoundHttpException;
        }

        return $doc;
    }
}
