<?php

namespace App\Actions\Fiscal;

use App\Audit\AuditLogger;
use App\Domain\Fiscal\Providers\FiscalProvider;
use App\Models\FiscalCertificate;
use App\Models\FiscalEntity;
use App\Models\NfseDistributionCursor;
use App\Models\NfseDocument;
use App\Models\NfseProfile;
use App\Models\NfseReceivedDocument;
use Illuminate\Support\Facades\DB;

/**
 * Distribuição do ADN por NSU (GET /DFe/{NSU}): guarda NFS-e e eventos em que a empresa figura,
 * avança o cursor só depois de gravar e reflete nas notas próprias os eventos feitos fora do
 * BarberVix (cancelamento e substituição pelo portal, por exemplo). Repetição de NSU é ignorada.
 */
final class SyncNfseDistribution
{
    public const MAX_BATCHES = 20;

    public function __construct(private readonly AuditLogger $audit, private readonly FiscalProvider $provider) {}

    /** @return array{received: int, last_nsu: int, outcome: string, error: string|null} */
    public function sync(FiscalEntity $entity): array
    {
        $profile = NfseProfile::query()->where('fiscal_entity_id', $entity->id)->first();
        $cert = FiscalCertificate::activeFor($entity->id);
        if ($profile === null || $cert === null || ! $cert->usable()) {
            return ['received' => 0, 'last_nsu' => 0, 'outcome' => 'skipped', 'error' => 'sem perfil ou certificado'];
        }
        $env = $profile->environment;
        $cnpj = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $entity->cnpj));
        // cnpjConsulta só quando o certificado é de outro titular (procuração)
        $query = $cert->holder_document === $cnpj ? null : $cnpj;
        $received = 0;
        $cursor = NfseDistributionCursor::query()->firstOrCreate(['fiscal_entity_id' => $entity->id, 'environment' => $env], ['last_nsu' => 0]);
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $r = $this->provider->distribution($cert, $env, $cursor->last_nsu, $query);
            if (! $r->ok()) {
                $cursor->forceFill(['last_error_code' => $r->firstError()['code'] ?? $r->outcome, 'synced_at' => now()])->save();

                return ['received' => $received, 'last_nsu' => $cursor->last_nsu, 'outcome' => $r->outcome, 'error' => $r->firstError()['message'] ?? null];
            }
            /** @var list<array{nsu: int, access_key: string|null, type: string, event_type: string|null, xml: string, generated_at: string|null}> $docs */
            $docs = $r->data['documents'];
            $new = 0;
            DB::transaction(function () use ($docs, $entity, $env, $cursor, &$new) {
                $c = NfseDistributionCursor::query()->whereKey($cursor->id)->lockForUpdate()->firstOrFail();
                foreach ($docs as $item) {
                    if (NfseReceivedDocument::query()->where('fiscal_entity_id', $entity->id)->where('environment', $env)->where('nsu', $item['nsu'])->exists()) {
                        continue;
                    }
                    $own = $item['access_key'] !== null ? NfseDocument::query()->where('fiscal_entity_id', $entity->id)->where('access_key', $item['access_key'])->lockForUpdate()->first() : null;
                    NfseReceivedDocument::query()->create([
                        'fiscal_entity_id' => $entity->id, 'environment' => $env, 'nsu' => $item['nsu'], 'access_key' => $item['access_key'],
                        'document_type' => $item['type'], 'event_type' => $item['event_type'], 'xml' => $item['xml'], 'xml_sha256' => hash('sha256', $item['xml']),
                        'generated_at' => $item['generated_at'], 'document_id' => $own?->id,
                    ]);
                    $new++;
                    if ($own !== null && $item['type'] === 'EVENTO') {
                        $this->reflect($own, (string) $item['event_type']);
                    }
                }
                $max = $docs === [] ? $c->last_nsu : max($c->last_nsu, ...array_column($docs, 'nsu'));
                $c->forceFill(['last_nsu' => $max, 'synced_at' => now(), 'last_error_code' => null])->save();
                $cursor->setRawAttributes($c->getAttributes(), true);
            });
            $received += $new;
            if ($new === 0) {
                break; // sem novidade: fim do lote
            }
        }

        return ['received' => $received, 'last_nsu' => $cursor->last_nsu, 'outcome' => 'ok', 'error' => null];
    }

    /** Eventos registrados fora daqui mudam o estado da nota própria. */
    private function reflect(NfseDocument $doc, string $eventType): void
    {
        $to = match ($eventType) {
            'CANCELAMENTO', 'CANCELAMENTO_DEFERIDO_ANALISE_FISCAL', 'CANCELAMENTO_POR_OFICIO' => NfseDocument::CANCELLED,
            'CANCELAMENTO_POR_SUBSTITUICAO' => NfseDocument::REPLACED,
            default => null,
        };
        if ($to === null || ! in_array($doc->status, [NfseDocument::AUTHORIZED, NfseDocument::CANCEL_PENDING], true)) {
            return;
        }
        $before = $doc->status;
        $doc->forceFill(['status' => $to, 'cancelled_at' => $to === NfseDocument::CANCELLED ? now() : $doc->cancelled_at])->save();
        $this->audit->record('nfse.event_received', $doc, ['status' => $before], ['status' => $to, 'event' => $eventType], $doc->unit_id);
    }
}
