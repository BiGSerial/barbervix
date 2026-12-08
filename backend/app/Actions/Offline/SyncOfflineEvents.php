<?php

namespace App\Actions\Offline;

use App\Actions\Cash\ManageCash;
use App\Actions\Queue\ManageQueue;
use App\Actions\Tabs\ManageTab;
use App\Audit\AuditLogger;
use App\Domain\Offline\EcdsaSignature;
use App\Domain\Offline\OfflineReplay;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\Membership;
use App\Models\OfflineDevice;
use App\Models\OfflineEvent;
use App\Models\OfflineGrant;
use App\Models\Tab;
use App\Models\Visit;
use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sincronização do diário offline (O6–O11): confere a integridade do diário e reaplica cada fato
 * pelas mesmas regras online, como o operador e na hora estimada. Nada é corrigido em silêncio.
 */
final class SyncOfflineEvents
{
    private const CLOCK_TOLERANCE_MS = 300_000;

    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly OfflineReplay $replay,
        private readonly ManageQueue $queue,
        private readonly ManageTab $tabs,
        private readonly ManageCash $cash,
    ) {}

    /**
     * @param  list<array{body: string, hash: string, signature: string}>  $events
     * @return array<string, mixed>
     */
    public function __invoke(OfflineDevice $device, array $events): array
    {
        // Um sincronismo por aparelho de cada vez.
        DB::select('SELECT pg_advisory_lock(hashtext(?))', ['offline_sync:'.$device->id]);
        try {
            return $this->run($device, $events);
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtext(?))', ['offline_sync:'.$device->id]);
        }
    }

    /**
     * @param  list<array{body: string, hash: string, signature: string}>  $events
     * @return array<string, mixed>
     */
    private function run(OfflineDevice $device, array $events): array
    {
        $device->refresh();
        if ($device->status !== OfflineDevice::ACTIVE) {
            throw new BusinessRuleException($device->status === OfflineDevice::BLOCKED ? 'device_blocked' : 'device_revoked',
                $device->status === OfflineDevice::BLOCKED ? 'Aparelho bloqueado por diário inconsistente. A gerência precisa revisar.' : 'Este aparelho foi revogado.', 409);
        }
        $receivedAt = CarbonImmutable::now();
        $results = [];
        $counts = ['applied' => 0, 'rejected' => 0, 'flagged' => 0, 'repeated' => 0];
        $previousEstimate = OfflineEvent::query()->where('device_id', $device->id)->orderByDesc('sequence')->value('estimated_at');
        $previousEstimate = $previousEstimate ? CarbonImmutable::parse((string) $previousEstimate) : null;

        foreach ($events as $index => $raw) {
            $body = json_decode($raw['body'], true);
            $id = is_array($body) && is_string($body['id'] ?? null) ? $body['id'] : null;
            if ($id !== null && ($known = OfflineEvent::query()->whereKey($id)->where('device_id', $device->id)->first()) !== null) {
                $results[] = $this->result($known) + ['repeated' => true]; // O7
                $counts['repeated']++;

                continue;
            }
            $problem = $this->integrityProblem($device, $raw, $body);
            if ($problem !== null) {
                $this->block($device, $problem, $index);
            }
            /** @var array{id: string, seq: int, prev: string, type: string, payload: array<string, mixed>, operator: string|null, device_time: int, grant: string|null} $body */
            $event = $this->store($device, $raw, $body, $receivedAt);
            [$estimate, $flag] = $this->estimate($event, $body, $previousEstimate, $receivedAt);
            $previousEstimate = $estimate;
            $event->setAttribute('estimated_at', $estimate);
            if ($flag !== null) {
                $event->flagged = true;
                $event->message = $flag;
                $counts['flagged']++;
            }
            $this->apply($device, $event, $body, $estimate);
            $counts[$event->status === OfflineEvent::APPLIED ? 'applied' : 'rejected']++;
            $results[] = $this->result($event);
        }
        $device->forceFill(['last_sync_at' => now()])->save();
        if ($counts['applied'] + $counts['rejected'] > 0) {
            $this->audit->record('offline.synced', $device, null, [
                'applied' => $counts['applied'], 'rejected' => $counts['rejected'], 'flagged' => $counts['flagged'],
            ], $device->unit_id);
        }

        return ['counts' => $counts, 'results' => $results, 'device' => ['last_sequence' => $device->last_sequence, 'last_hash' => $device->last_hash]];
    }

    /** @param  array{body: string, hash: string, signature: string}  $raw */
    private function integrityProblem(OfflineDevice $device, array $raw, mixed $body): ?string
    {
        if (! is_array($body) || ! is_string($body['id'] ?? null) || ! is_int($body['seq'] ?? null) || ! is_string($body['prev'] ?? null)
            || ! is_string($body['type'] ?? null) || ! is_array($body['payload'] ?? null) || ! is_int($body['device_time'] ?? null)) {
            return 'Evento malformado.';
        }
        if (! preg_match('/^[0-9a-f-]{36}$/', $body['id'])) {
            return 'Identificador inválido.';
        }
        if ($body['seq'] !== $device->last_sequence + 1) {
            return 'Sequência fora de ordem ou com lacuna (esperado '.($device->last_sequence + 1).', recebido '.$body['seq'].').';
        }
        if (! hash_equals($device->last_hash, $body['prev'])) {
            return 'Encadeamento quebrado: o evento não aponta para o anterior.';
        }
        if (! hash_equals(hash('sha256', $body['prev'].$raw['body']), $raw['hash'])) {
            return 'Conteúdo alterado: o hash não confere.';
        }
        if (! EcdsaSignature::verify($raw['hash'], $raw['signature'], $device->public_key)) {
            return 'Assinatura do aparelho não confere.';
        }

        return null;
    }

    private function block(OfflineDevice $device, string $problem, int $index): never
    {
        DB::transaction(function () use ($device, $problem) {
            $device->forceFill(['status' => OfflineDevice::BLOCKED])->save();
            $this->audit->record('offline.device_blocked', $device, null, ['reason' => $problem, 'sequence' => $device->last_sequence + 1], $device->unit_id);
        });

        throw new BusinessRuleException('integrity_failed', 'Diário do aparelho inconsistente: '.$problem.' O aparelho foi bloqueado; a gerência precisa revisar.', 409, [], ['index' => $index]);
    }

    /**
     * @param  array{body: string, hash: string, signature: string}  $raw
     * @param  array{id: string, seq: int, prev: string, type: string, payload: array<string, mixed>, operator: string|null, device_time: int, grant: string|null}  $body
     */
    private function store(OfflineDevice $device, array $raw, array $body, CarbonImmutable $receivedAt): OfflineEvent
    {
        $event = new OfflineEvent([
            'unit_id' => $device->unit_id, 'device_id' => $device->id,
            'grant_id' => is_string($body['grant'] ?? null) && preg_match('/^[0-9a-f-]{36}$/', $body['grant']) ? $body['grant'] : null,
            'sequence' => $body['seq'], 'prev_hash' => $body['prev'], 'hash' => $raw['hash'], 'signature' => $raw['signature'], 'body' => $raw['body'],
            'type' => mb_substr($body['type'], 0, 20), 'payload' => $body['payload'],
            'operator_membership_id' => is_string($body['operator'] ?? null) && preg_match('/^[0-9a-f-]{36}$/', $body['operator']) ? $body['operator'] : null,
            'device_time' => CarbonImmutable::createFromTimestampMs($body['device_time']), 'received_at' => $receivedAt,
            'status' => OfflineEvent::REJECTED, 'flagged' => false,
        ]);
        $event->id = $body['id'];

        return $event;
    }

    /**
     * Hora estimada (O8) e alerta de relógio implausível (O10).
     *
     * @param  array{device_time: int}  $body
     * @return array{0: CarbonImmutable, 1: string|null}
     */
    private function estimate(OfflineEvent $event, array $body, ?CarbonImmutable $previous, CarbonImmutable $receivedAt): array
    {
        $grant = $event->grant_id ? OfflineGrant::query()->whereKey($event->grant_id)->where('device_id', $event->device_id)->first() : null;
        $estimate = CarbonImmutable::createFromTimestampMs($body['device_time'] - ($grant->skew_ms ?? 0));
        $flag = null;
        if ($grant !== null && ($estimate->lessThan(CarbonImmutable::instance($grant->issued_at)->subMilliseconds(self::CLOCK_TOLERANCE_MS))
            || $estimate->greaterThan(CarbonImmutable::instance($grant->expires_at)->addMilliseconds(self::CLOCK_TOLERANCE_MS)))) {
            $flag = 'Hora do aparelho fora da janela da autorização.';
        }
        if ($previous !== null && $estimate->lessThan($previous->subMinute())) {
            $flag = 'Hora do aparelho voltou em relação ao evento anterior.';
        }
        if ($estimate->greaterThan($receivedAt->addMinutes(2))) {
            $flag = 'Hora do aparelho no futuro.';
        }
        if ($previous !== null && $estimate->lessThan($previous)) {
            $estimate = $previous;
        }
        if ($estimate->greaterThan($receivedAt)) {
            $estimate = $receivedAt;
        }

        return [$estimate, $flag];
    }

    /** @param  array{id: string, type: string, payload: array<string, mixed>, operator: string|null}  $body */
    private function apply(OfflineDevice $device, OfflineEvent $event, array $body, CarbonImmutable $at): void
    {
        try {
            DB::transaction(function () use ($device, $event, $body, $at) {
                [$grant, $membership] = $this->authorize($device, $event, $body, $at);
                $this->asOperator($membership, $at, fn () => $this->replay->during($event->id, fn () => $this->dispatch($device, $body, $grant)));
                $event->status = OfflineEvent::APPLIED;
                $this->persist($device, $event);
            });
        } catch (BusinessRuleException|ValidationException|HttpException $e) {
            [$code, $message] = match (true) {
                $e instanceof BusinessRuleException => [$e->errorCode, $e->getMessage()],
                $e instanceof ValidationException => ['validation_failed', collect($e->errors())->flatten()->first() ?? $e->getMessage()],
                default => ['not_allowed', $e->getStatusCode() === 404 ? 'Registro não encontrado.' : 'Ação não permitida.'],
            };
            $event->status = OfflineEvent::REJECTED;
            $event->error_code = mb_substr((string) $code, 0, 60);
            $event->message = mb_substr(trim(($event->message ? $event->message.' ' : '').$message), 0, 300);
            DB::transaction(fn () => $this->persist($device, $event));
        }
    }

    private function persist(OfflineDevice $device, OfflineEvent $event): void
    {
        $event->organization_id = $device->organization_id;
        $event->save();
        $device->forceFill(['last_sequence' => $event->sequence, 'last_hash' => $event->hash])->save();
    }

    /**
     * O9: autorização, operador e operação.
     *
     * @param  array{type: string, payload: array<string, mixed>, operator: string|null}  $body
     * @return array{0: OfflineGrant, 1: Membership}
     */
    private function authorize(OfflineDevice $device, OfflineEvent $event, array $body, CarbonImmutable $at): array
    {
        $grant = $event->grant_id ? OfflineGrant::query()->whereKey($event->grant_id)->where('device_id', $device->id)->first() : null;
        if ($grant === null) {
            throw new BusinessRuleException('grant_missing', 'Evento sem autorização offline válida.', 409);
        }
        if ($at->greaterThan(CarbonImmutable::instance($grant->expires_at))) {
            throw new BusinessRuleException('grant_expired', 'Registrado depois do vencimento da autorização offline.', 409);
        }
        $operations = $event->operator_membership_id ? ($grant->operators[$event->operator_membership_id] ?? null) : null;
        if ($operations === null) {
            throw new BusinessRuleException('operator_not_authorized', 'Operador fora da autorização offline.', 409);
        }
        if (! in_array($body['type'], $operations, true)) {
            throw new BusinessRuleException('operation_not_allowed', 'Operação não liberada offline para este operador.', 409);
        }
        $membership = Membership::query()->with(['user', 'role', 'units'])->whereKey($event->operator_membership_id)->first();
        if ($membership === null || ! $membership->isActive() || ! $membership->canAccessUnit($device->unit)) {
            throw new BusinessRuleException('operator_inactive', 'O operador não tem mais acesso à unidade.', 409);
        }

        return [$grant, $membership];
    }

    /**
     * Executa como o operador do evento e na hora estimada; restaura tudo depois.
     *
     * @param  callable(): mixed  $callback
     */
    private function asOperator(Membership $membership, CarbonImmutable $at, callable $callback): void
    {
        $previousMembership = $this->context->membership();
        /** @var Authenticatable|null $previousUser */
        $previousUser = Auth::user();
        $previousNow = Carbon::getTestNow();
        $this->context->set($this->context->organization(), $membership);
        Auth::setUser($membership->user);
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
        try {
            $callback();
        } finally {
            Carbon::setTestNow($previousNow);
            CarbonImmutable::setTestNow($previousNow);
            $this->context->set($this->context->organization(), $previousMembership);
            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            }
        }
    }

    /** @param  array{id: string, type: string, payload: array<string, mixed>}  $body */
    private function dispatch(OfflineDevice $device, array $body, OfflineGrant $grant): void
    {
        $p = $body['payload'];
        $str = fn (string $k): string => is_string($p[$k] ?? null) ? $p[$k] : throw new BusinessRuleException('invalid_payload', "Campo {$k} ausente.", 422);
        $visit = fn (): Visit => Visit::query()->with('unit')->whereKey($str('visit_id'))->where('unit_id', $device->unit_id)->first()
            ?? throw new BusinessRuleException('visit_not_found', 'Passagem não encontrada nesta unidade.', 404);
        $tab = function () use ($visit): Tab {
            $v = $visit();

            return Tab::query()->with(['unit', 'items'])->where('visit_id', $v->id)->first()
                ?? throw new BusinessRuleException('tab_not_found', 'Comanda ainda não existe para esta passagem.', 404);
        };
        $unit = $device->unit;

        match ($body['type']) {
            'walk_in' => $this->queue->walkIn($unit, [
                'id' => $str('visit_id'), 'name' => mb_substr($str('name'), 0, 40),
                'professional_id' => is_string($p['professional_id'] ?? null) ? $p['professional_id'] : null,
                'service_ids' => array_values(array_filter((array) ($p['service_ids'] ?? []), 'is_string')),
            ], (string) Auth::id()),
            'check_in' => $this->queue->checkIn(
                Appointment::query()->whereKey($str('appointment_id'))->where('unit_id', $unit->id)->first()
                    ?? throw new BusinessRuleException('appointment_not_found', 'Agendamento não encontrado.', 404),
                'reception', (string) Auth::id(), $str('visit_id')),
            'call' => $this->queue->callVisit($visit(), $str('professional_id'), $body['id']),
            'transition' => in_array($p['action'] ?? null, ['start', 'finish', 'missed', 'left', 'recall'], true)
                ? $this->queue->transition($visit(), (string) $p['action'])
                : throw new BusinessRuleException('operation_not_allowed', 'Mudança não liberada offline.', 409),
            'add_item' => (function () use ($tab, $str) {
                $t = $tab();
                $this->tabs->addItem($t, $t->version, ['id' => $str('item_id'), 'service_id' => $str('service_id')]);
            })(),
            'pay' => (function () use ($tab, $str, $p, $grant) {
                $t = $tab();
                $parts = array_values(array_map(fn ($x) => [
                    'method_id' => (string) ($x['method_id'] ?? ''), 'amount_cents' => (int) ($x['amount_cents'] ?? 0),
                    'received_cents' => isset($x['received_cents']) ? (int) $x['received_cents'] : null, 'reference' => isset($x['reference']) ? (string) $x['reference'] : null,
                ], array_filter((array) ($p['parts'] ?? []), 'is_array')));
                $sum = array_sum(array_column($parts, 'amount_cents'));
                if ($sum > $grant->max_payment_cents) {
                    throw new BusinessRuleException('offline_limit', 'Pagamento offline acima do teto da autorização.', 409);
                }
                $this->cash->pay($t, $t->version, $str('request_id'), $parts);
            })(),
            default => throw new BusinessRuleException('operation_not_allowed', 'Tipo de evento desconhecido.', 409),
        };
    }

    /** @return array<string, mixed> */
    private function result(OfflineEvent $e): array
    {
        return ['id' => $e->id, 'seq' => $e->sequence, 'status' => $e->status, 'flagged' => $e->flagged, 'code' => $e->error_code, 'message' => $e->message];
    }
}
