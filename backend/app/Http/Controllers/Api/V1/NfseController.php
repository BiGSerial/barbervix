<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fiscal\ManageFiscalCertificate;
use App\Actions\Fiscal\ManageNfse;
use App\Actions\Fiscal\SyncNfseDistribution;
use App\Actions\Fiscal\TransmitNfse;
use App\Domain\Access\Permission;
use App\Domain\Fiscal\Nfse\DanfsePdf;
use App\Domain\Fiscal\Nfse\EventBuilder;
use App\Domain\Fiscal\Nfse\NfseSchema;
use App\Domain\Fiscal\Providers\FiscalProvider;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\FiscalCertificate;
use App\Models\FiscalEntity;
use App\Models\NfseDistributionCursor;
use App\Models\NfseDocument;
use App\Models\NfseProfile;
use App\Models\NfseReceivedDocument;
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

/**
 * NFS-e Nacional: configuração, certificado, rascunhos validados no XSD e, com a transmissão
 * habilitada no servidor, assinatura, envio, consulta, cancelamento, substituição, distribuição
 * e DANFSe. As ações possíveis de cada nota vêm do servidor (allowed_actions).
 */
final class NfseController extends Controller
{
    public const TRANSMISSION_NOTICE = 'Rascunho validado no XSD oficial 1.02, sem assinatura e não transmitido. Não é nota fiscal. A emissão depende de certificado ICP-Brasil, autorização do emitente e homologação na Produção Restrita.';

    public const DISABLED_NOTICE = 'Transmissão ao Sistema Nacional desligada neste servidor (NFSE_TRANSMISSION_ENABLED). A integração foi testada só com respostas simuladas; a homologação na Produção Restrita ainda não foi feita.';

    public const HOMOLOGATION_NOTICE = 'Ambiente de homologação (Produção Restrita): notas sem validade jurídica.';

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
        $active = NfseDocument::query()->whereIn('unit_id', $units->pluck('id'))->whereIn('status', NfseDocument::LIVE)->pluck('tab_id')->all();
        $candidates = Tab::query()->with('items')->whereIn('unit_id', $units->pluck('id'))->whereIn('status', [Tab::CLOSED, Tab::PAID])
            ->whereBetween('business_date', [$from->toDateString(), $from->endOfMonth()->toDateString()])->whereNotIn('id', $active)
            ->orderByDesc('business_date')->orderByDesc('number')->limit(100)->get()
            ->map(function (Tab $t) {
                try {
                    $a = ManageNfse::amounts($t);

                    return ['tab_id' => $t->id, 'number' => $t->number, 'date' => $t->business_date->format('d/m/Y'), 'services' => $a['names'],
                        'service_cents' => $a['service_cents'] - $a['discount_cents'], 'blocked' => null, 'paid' => $t->status === Tab::PAID];
                } catch (BusinessRuleException $e) {
                    return $e->errorCode === 'nfse_no_services' ? null : ['tab_id' => $t->id, 'number' => $t->number, 'date' => $t->business_date->format('d/m/Y'),
                        'services' => '', 'service_cents' => 0, 'blocked' => $e->getMessage(), 'paid' => $t->status === Tab::PAID];
                }
            })->filter()->values();
        $manage = $this->context->can(Permission::NfseManage);
        $transmit = $this->context->can(Permission::NfseTransmit);
        $enabled = (bool) config('fiscal.nfse.transmission_enabled');
        $cert = FiscalCertificate::activeFor($entity->id);
        $cursor = NfseDistributionCursor::query()->where('fiscal_entity_id', $entity->id)->where('environment', $profile->environment)->first();
        $tz = $units->first()->timezone ?? 'America/Sao_Paulo';

        return response()->json(['data' => [
            'entity' => ['id' => $entity->id, 'label' => $entity->label(), 'cnpj' => $entity->formattedCnpj(), 'city_ibge' => $entity->city_ibge],
            'profile' => $profile->only(['environment', 'series', 'op_simp_nac', 'reg_ap_trib_sn', 'reg_esp_trib', 'national_service_code', 'municipal_service_code',
                'service_description', 'trib_issqn', 'ret_issqn', 'iss_rate_bp', 'ibscbs_cst', 'ibscbs_class_trib', 'ibscbs_ind_final', 'ibscbs_ind_op']) + ['configured' => $profile->exists],
            'missing' => ManageNfse::missing($entity, $profile),
            'documents' => $docs->map(fn (NfseDocument $d) => $this->present($d, $manage, $transmit, $enabled))->values(),
            'candidates' => $manage ? $candidates : [],
            'transmission' => ['available' => $enabled, 'notice' => $enabled ? self::HOMOLOGATION_NOTICE : self::DISABLED_NOTICE,
                'production_enabled' => (bool) config('fiscal.nfse.production_enabled'), 'signature_profile' => config('fiscal.nfse.signature_profile')],
            'certificate' => $cert === null ? null : [
                'id' => $cert->id, 'holder_name' => $cert->holder_name, 'holder_type' => $cert->holder_type, 'mode' => $cert->mode,
                'mode_label' => $cert->mode === 'own' ? 'Da própria empresa' : 'De terceiro, com procuração eletrônica',
                'issuer' => $cert->issuer, 'valid_to' => $cert->valid_to->format('d/m/Y'), 'expires_in_days' => (int) now()->diffInDays($cert->valid_to, false),
                'fingerprint' => substr($cert->fingerprint_sha256, 0, 16), 'usable' => $cert->usable(),
            ],
            'distribution' => $cursor === null ? null : ['last_nsu' => $cursor->last_nsu, 'synced_at' => $cursor->synced_at?->setTimezone($tz)->format('d/m/Y H:i'),
                'error' => $cursor->last_error_code, 'received' => NfseReceivedDocument::query()->where('fiscal_entity_id', $entity->id)->where('environment', $profile->environment)->count()],
        ], 'meta' => [
            'schema' => ['version' => config('fiscal.nfse.schema_version'), 'installed' => NfseSchema::installed()],
            'options' => ['op_simp_nac' => NfseProfile::OP_SIMP_NAC, 'reg_ap_trib_sn' => NfseProfile::REG_AP_TRIB_SN, 'reg_esp_trib' => NfseProfile::REG_ESP_TRIB,
                'trib_issqn' => NfseProfile::TRIB_ISSQN, 'ret_issqn' => NfseProfile::RET_ISSQN, 'cancel_reasons' => EventBuilder::CANCEL_REASONS,
                'replace_reasons' => self::REPLACE_REASONS],
            'ibscbs_required_from' => ManageNfse::IBSCBS_REQUIRED_FROM,
            'can_configure' => $this->context->can(Permission::FiscalManage), 'can_prepare' => $manage, 'can_transmit' => $transmit,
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
            // IBS/CBS: códigos definidos pelo contador (tabelas oficiais de CST e cClassTrib); só formato aqui
            'ibscbs_cst' => ['nullable', 'regex:/^[0-9]{3}$/', 'required_with:ibscbs_class_trib'],
            'ibscbs_class_trib' => ['nullable', 'regex:/^[0-9]{6}$/', 'required_with:ibscbs_cst'],
            'ibscbs_ind_final' => ['nullable', Rule::in(['0', '1', 0, 1])],
            'ibscbs_ind_op' => ['nullable', 'regex:/^[0-9]{6}$/'],
        ]);
        $entity = $this->entity($data['fiscal_entity_id']);
        unset($data['fiscal_entity_id']);
        foreach (['op_simp_nac', 'reg_ap_trib_sn', 'reg_esp_trib', 'trib_issqn', 'ret_issqn', 'ibscbs_cst', 'ibscbs_class_trib', 'ibscbs_ind_final', 'ibscbs_ind_op'] as $k) {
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

    public function transmit(string $document, TransmitNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $doc = $nfse->queue($this->document($document));

        return response()->json(['data' => ['status' => $doc->status, 'status_label' => NfseDocument::LABELS[$doc->status]]], 202);
    }

    public function refresh(string $document, TransmitNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $doc = $this->document($document);
        if (! config('fiscal.nfse.transmission_enabled')) {
            throw new BusinessRuleException('nfse_transmission_disabled', self::DISABLED_NOTICE, 409);
        }
        if (! in_array($doc->status, [NfseDocument::UNKNOWN, NfseDocument::SUBMITTING], true)) {
            throw new BusinessRuleException('invalid_transition', 'Só notas sem resposta são consultadas.', 409);
        }
        $nfse->recover($doc->id);
        $doc->refresh();

        return response()->json(['data' => ['status' => $doc->status, 'status_label' => NfseDocument::LABELS[$doc->status]]]);
    }

    public function cancel(Request $request, string $document, TransmitNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $data = $request->validate(['reason_code' => ['required', Rule::in(array_keys(EventBuilder::CANCEL_REASONS))], 'reason' => ['required', 'string', 'min:15', 'max:255']]);
        $event = $nfse->cancel($this->document($document), (string) $data['reason_code'], $data['reason']);
        $doc = NfseDocument::query()->whereKey($event->document_id)->firstOrFail();

        return response()->json(['data' => ['status' => $doc->status, 'status_label' => NfseDocument::LABELS[$doc->status], 'event_status' => $event->status,
            'error' => $event->error_message]]);
    }

    public function replace(Request $request, string $document, ManageNfse $nfse): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $data = $request->validate(['reason_code' => ['required', Rule::in(array_keys(self::REPLACE_REASONS))], 'reason' => ['nullable', 'string', 'min:15', 'max:255']]);
        $original = $this->document($document);
        $tab = Tab::query()->whereKey($original->tab_id)->firstOrFail();
        $doc = $nfse->prepare($tab, $original, (string) $data['reason_code'], $data['reason'] ?? null);

        return response()->json(['data' => ['id' => $doc->id, 'dps_id' => $doc->dps_id, 'number' => $doc->number]], 201);
    }

    public function authorizedXml(string $document): Response
    {
        $this->authorizePermission(Permission::NfseView);
        $doc = $this->document($document);
        if ($doc->authorized_xml === null) {
            throw new NotFoundHttpException;
        }

        return response($doc->authorized_xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="nfse-'.$doc->access_key.'.xml"',
        ]);
    }

    public function danfse(string $document): Response
    {
        $this->authorizePermission(Permission::NfseView);
        $doc = $this->document($document);
        if ($doc->authorized_xml === null) {
            throw new NotFoundHttpException;
        }
        $mark = match ($doc->status) {
            NfseDocument::CANCELLED => 'CANCELADA',
            NfseDocument::REPLACED => 'SUBSTITUÍDA',
            default => null,
        };

        return response(DanfsePdf::render($doc->authorized_xml, $mark), 200, [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="danfse-'.$doc->nfse_number.'.pdf"',
        ]);
    }

    public function uploadCertificate(Request $request, ManageFiscalCertificate $certificates): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $data = $request->validate([
            'fiscal_entity_id' => ['required', 'uuid'], 'file' => ['required', 'file', 'max:64', 'extensions:pfx,p12'],
            'password' => ['required', 'string', 'max:200'], 'mode' => ['required', Rule::in(['own', 'delegated'])],
        ]);
        $entity = $this->entity($data['fiscal_entity_id']);
        $cert = $certificates->upload($entity, (string) $request->file('file')?->get(), $data['password'], $data['mode']);

        return response()->json(['data' => ['id' => $cert->id, 'holder_name' => $cert->holder_name, 'valid_to' => $cert->valid_to->format('d/m/Y')]], 201);
    }

    public function revokeCertificate(Request $request, string $certificate, ManageFiscalCertificate $certificates): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $cert = FiscalCertificate::query()->whereKey($certificate)->first();
        if ($cert === null) {
            throw new NotFoundHttpException;
        }
        $this->entity($cert->fiscal_entity_id);
        $certificates->revoke($cert, $data['reason']);

        return response()->json(['data' => ['revoked' => true]]);
    }

    public function syncDistribution(Request $request, SyncNfseDistribution $sync): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $data = $request->validate(['fiscal_entity_id' => ['required', 'uuid']]);
        if (! config('fiscal.nfse.transmission_enabled')) {
            throw new BusinessRuleException('nfse_transmission_disabled', self::DISABLED_NOTICE, 409);
        }

        return response()->json(['data' => $sync->sync($this->entity($data['fiscal_entity_id']))]);
    }

    public function agreement(Request $request, FiscalProvider $provider): JsonResponse
    {
        $this->authorizePermission(Permission::NfseTransmit);
        $data = $request->validate(['fiscal_entity_id' => ['required', 'uuid']]);
        $entity = $this->entity($data['fiscal_entity_id']);
        $cert = TransmitNfse::certificateFor($entity);
        $r = $provider->municipalAgreement($cert, ManageNfse::profile($entity)->environment, (string) $entity->city_ibge);
        if (! $r->ok()) {
            throw new BusinessRuleException('nfse_provider_error', $r->firstError()['message'] ?? 'O Sistema Nacional não respondeu.', 502);
        }

        return response()->json(['data' => $r->data['agreement']]);
    }

    /** TSCodJustSubst (XSD 1.02) */
    public const REPLACE_REASONS = [
        '01' => 'Desenquadramento de NFS-e do Simples Nacional', '02' => 'Enquadramento de NFS-e no Simples Nacional',
        '03' => 'Inclusão retroativa de imunidade/isenção', '04' => 'Exclusão retroativa de imunidade/isenção',
        '05' => 'Rejeição pelo tomador ou intermediário responsável pelo recolhimento', '99' => 'Outros',
    ];

    /** @return array<string, mixed> */
    private function present(NfseDocument $d, bool $manage, bool $transmit, bool $enabled): array
    {
        $actions = ['download'];
        if ($manage && $d->status === NfseDocument::PREPARED) {
            $actions[] = 'discard';
        }
        if ($transmit && $enabled) {
            $actions = array_merge($actions, match ($d->status) {
                NfseDocument::PREPARED => ['transmit'],
                NfseDocument::UNKNOWN, NfseDocument::SUBMITTING => ['refresh'],
                NfseDocument::AUTHORIZED => ['cancel', 'replace'],
                default => [],
            });
        }
        if ($d->authorized_xml !== null) {
            $actions = array_merge($actions, ['authorized_xml', 'danfse']);
        }
        $base = "/api/v1/organizations/{$d->organization_id}/fiscal/nfse/documents/{$d->id}";

        return [
            'id' => $d->id, 'number' => $d->number, 'series' => $d->series, 'dps_id' => $d->dps_id, 'status' => $d->status,
            'status_label' => NfseDocument::LABELS[$d->status] ?? $d->status, 'environment' => $d->environment,
            'tab_number' => $d->tab->number, 'competence' => $d->competence->format('d/m/Y'), 'service_cents' => $d->service_cents, 'discount_cents' => $d->discount_cents,
            'xml_sha256' => $d->xml_sha256, 'discard_reason' => $d->discard_reason, 'access_key' => $d->access_key, 'nfse_number' => $d->nfse_number,
            'authorized_at' => $d->authorized_at?->format('d/m/Y H:i'), 'error' => $d->last_error_code === null ? null : ['code' => $d->last_error_code, 'message' => $d->last_error_message],
            'replaces_document_id' => $d->replaces_document_id, 'cancel_reason' => $d->cancel_reason,
            'download_url' => $base.'/xml', 'authorized_xml_url' => $base.'/authorized-xml', 'danfse_url' => $base.'/danfse',
            'allowed_actions' => array_values(array_unique($actions)),
        ];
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
