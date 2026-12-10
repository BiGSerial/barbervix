<?php

namespace App\Actions\Accounting;

use App\Audit\AuditLogger;
use App\Domain\Closing\ClosingChecklist;
use App\Domain\Closing\ClosingDataset;
use App\Domain\Closing\ClosingNotifier;
use App\Domain\Closing\ClosingScope;
use App\Domain\Closing\ClosingSnapshot;
use App\Exceptions\BusinessRuleException;
use App\Models\AccountingExport;
use App\Models\PeriodClosing;
use App\Models\PeriodClosingDataset;
use App\Models\PeriodClosingEvent;
use App\Models\PeriodClosingVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Encerramento mensal (1.29). Transições:
 * aberto ⇄ em conferência → encerrado → disponibilizado → validado;
 * disponibilizado → encerrado (devolução do contador, com observação);
 * encerrado/disponibilizado/validado → em conferência (reabertura do proprietário, com motivo).
 */
final class ManageClosing
{
    /** ação => [estados de origem, estado de destino] */
    public const TRANSITIONS = [
        'review' => [[PeriodClosing::OPEN], PeriodClosing::REVIEW],
        'back_to_open' => [[PeriodClosing::REVIEW], PeriodClosing::OPEN],
        'close' => [[PeriodClosing::OPEN, PeriodClosing::REVIEW], PeriodClosing::CLOSED],
        'deliver' => [[PeriodClosing::CLOSED], PeriodClosing::DELIVERED],
        'validate' => [[PeriodClosing::DELIVERED], PeriodClosing::VALIDATED],
        'return' => [[PeriodClosing::DELIVERED], PeriodClosing::CLOSED],
        'reopen' => [PeriodClosing::LOCKED, PeriodClosing::REVIEW],
    ];

    public function __construct(private readonly AuditLogger $audit, private readonly ClosingNotifier $notifier) {}

    public static function find(ClosingScope $scope): ?PeriodClosing
    {
        return PeriodClosing::query()->where(fn ($q) => $scope->entity !== null ? $q->where('fiscal_entity_id', $scope->entity->id) : $q->whereNull('fiscal_entity_id'))
            ->whereDate('competence', $scope->month->toDateString())->first();
    }

    public function apply(ClosingScope $scope, string $action, ?string $note, User $actor): PeriodClosing
    {
        [$from, $to] = self::TRANSITIONS[$action] ?? throw new BusinessRuleException('invalid_action', 'Ação de encerramento desconhecida.', 422);
        if (in_array($action, ['reopen', 'return'], true) && mb_strlen(trim((string) $note)) < 3) {
            throw new BusinessRuleException('reason_required', 'Informe o motivo.', 422, ['note' => ['Obrigatório.']]);
        }
        if ($action === 'close' && $scope->month->format('Y-m') >= CarbonImmutable::now($scope->units->first()->timezone ?? 'America/Sao_Paulo')->format('Y-m')) {
            throw new BusinessRuleException('period_not_finished', 'Só é possível encerrar um mês que já terminou.', 422);
        }

        return DB::transaction(function () use ($scope, $action, $from, $to, $note, $actor) {
            if ($action === 'close') {
                // exclusiva: espera os lançamentos em andamento deste mês terminarem
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [ClosingScope::lockKey((string) $scope->units->first()?->organization_id, $scope->entity?->id, $scope->month->toDateString())]);
            }
            $closing = $this->row($scope);
            if (! in_array($closing->status, $from, true)) {
                throw new BusinessRuleException('invalid_transition', 'O mês está "'.PeriodClosing::LABELS[$closing->status].'": esta ação não se aplica agora.', 409);
            }
            $previous = $closing->status;
            if ($action === 'close') {
                $checklist = ClosingChecklist::run($scope);
                if (ClosingChecklist::blocked($checklist)) {
                    throw new BusinessRuleException('closing_blocked', 'Há pendências que impedem o encerramento.', 422, null, ['checklist' => $checklist]);
                }
                $version = $closing->version + 1;
                $dataset = ClosingDataset::capture($scope);
                $datasetSha = hash('sha256', ClosingSnapshot::canonical($dataset));
                $built = ClosingSnapshot::build($scope, $checklist, $version, $datasetSha);
                $v = new PeriodClosingVersion(['closing_id' => $closing->id, 'version' => $version, 'snapshot' => $built['snapshot'], 'sha256' => $built['sha256'],
                    'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 300) : null, 'created_by' => $actor->id]);
                $v->save();
                PeriodClosingDataset::store($v, $dataset, $datasetSha);
                $closing->forceFill(['version' => $version, 'current_version_id' => $v->id]);
            }
            if ($action === 'reopen') {
                // pacotes ainda não gerados desta versão não saem mais (o job confere de novo ao terminar)
                AccountingExport::query()->where('closing_id', $closing->id)->whereIn('status', ['queued', 'running'])
                    ->update(['status' => 'failed', 'error' => 'closing_changed', 'updated_at' => now()]);
            }
            $closing->forceFill(['status' => $to])->save();
            (new PeriodClosingEvent(['closing_id' => $closing->id, 'action' => $action, 'from_status' => $previous, 'to_status' => $to, 'version' => $closing->version,
                'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 300) : null, 'created_by' => $actor->id, 'created_at' => now()]))->save();
            if ($action === 'deliver') {
                $this->notifier->delivered($scope);
            }
            $this->audit->record('closing.'.$action, $closing, ['status' => $previous], ['status' => $to, 'version' => $closing->version, 'competence' => $scope->month->format('m/Y'), 'note' => $note]);

            return $closing;
        });
    }

    private function row(ClosingScope $scope): PeriodClosing
    {
        $existing = self::find($scope);
        if ($existing === null) {
            try {
                DB::transaction(fn () => (new PeriodClosing(['fiscal_entity_id' => $scope->entity?->id, 'competence' => $scope->month->toDateString(), 'status' => PeriodClosing::OPEN]))->save());
            } catch (UniqueConstraintViolationException) {
                // criado por outra pessoa ao mesmo tempo
            }
        }

        return PeriodClosing::query()->whereKey((self::find($scope) ?? throw new \LogicException('closing row'))->id)->lockForUpdate()->firstOrFail();
    }
}
