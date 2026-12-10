<?php

namespace App\Actions\Finance;

use App\Actions\Documents\ManageDocuments;
use App\Audit\AuditLogger;
use App\Domain\Documents\FileInspector;
use App\Domain\Reconciliation\StatementParser;
use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\ReconciliationMatch;
use App\Models\ReconciliationMatchEntry;
use App\Models\StatementImport;
use App\Models\StatementLine;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Conciliação (1.28): importa extrato como evidência, deduplica, e liga linhas a lançamentos por
 * confirmação humana (1:1, 1:N, N:1). Tarifa ou diferença vira lançamento justificado. Nada aqui
 * movimenta dinheiro nem acessa banco.
 */
final class ManageReconciliation
{
    /** Janela de datas para sugerir correspondência (compensação, D+1 de cartão etc.). */
    public const WINDOW_DAYS = 5;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ManageDocuments $documents,
        private readonly ManageLedger $ledger,
    ) {}

    /**
     * @param  array<string, mixed>|null  $mapping  CSV/XLSX: colunas escolhidas (sem ele, 422 mapping_required com sugestão)
     */
    public function import(FinancialAccount $account, UploadedFile $file, ?array $mapping, User $actor): StatementImport
    {
        $path = (string) $file->getRealPath();
        $info = FileInspector::inspect($path, $file->getClientOriginalExtension());
        $parsed = match ($info['extension']) {
            'ofx' => StatementParser::ofx((string) file_get_contents($path)),
            'xml' => stripos((string) file_get_contents($path), '<OFX>') !== false ? StatementParser::ofx((string) file_get_contents($path))
                : throw new BusinessRuleException('statement_format_unsupported', 'Este XML não é um extrato OFX. Outros layouts XML ainda não são lidos.', 422),
            'csv', 'txt' => $this->table(StatementParser::csvRows((string) file_get_contents($path)), $mapping),
            'xlsx' => $this->table(StatementParser::xlsxRows($path), $mapping),
            default => throw new BusinessRuleException('statement_format_unsupported', 'Envie o extrato em OFX, CSV ou XLSX.', 422),
        };
        if ($parsed['lines'] === []) {
            throw new BusinessRuleException('statement_empty', 'Nenhum lançamento encontrado no arquivo.', 422);
        }
        $dates = array_column($parsed['lines'], 'date');
        $from = $parsed['from'] ?? min($dates);
        $to = $parsed['to'] ?? max($dates);
        $hint = preg_replace('/\D/', '', (string) $account->account_hint) ?? '';
        $mismatch = $parsed['account_ref'] !== null && $hint !== '' && ! str_ends_with($parsed['account_ref'], substr($hint, -4)) && ! str_ends_with($hint, $parsed['account_ref']);

        // chave de deduplicação: FITID quando houver; senão data+valor+descrição+ocorrência no arquivo
        $seen = [];
        $lines = [];
        foreach ($parsed['lines'] as $l) {
            $base = $l['reference'] !== null && $info['extension'] !== 'csv' ? 'ref|'.$l['reference'] : implode('|', [$l['date'], $l['amount_cents'], mb_strtolower($l['description'])]);
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $lines[] = $l + ['dedupe_key' => hash('sha256', $account->id.'|'.$base.'|'.$seen[$base])];
        }
        $existing = StatementLine::query()->where('financial_account_id', $account->id)->where('status', '!=', StatementLine::STAGED)
            ->whereIn('dedupe_key', array_column($lines, 'dedupe_key'))->pluck('dedupe_key')->flip();
        if (count($existing) === count($lines)) {
            throw new BusinessRuleException('statement_already_imported', 'Todas as transações deste arquivo já foram importadas nesta conta.', 409);
        }

        try {
            $document = $this->documents->upload($file, ['kind' => 'statement', 'unit_id' => $account->unit_id, 'competence' => substr($to, 0, 7),
                'title' => 'Extrato '.$account->name.' '.CarbonImmutable::parse($from)->format('d-m-Y').' a '.CarbonImmutable::parse($to)->format('d-m-Y')]);
        } catch (BusinessRuleException $e) {
            if ($e->errorCode !== 'document_duplicate') {
                throw $e;
            }
            $document = null; // o mesmo arquivo já está guardado; a deduplicação é pelas linhas
        }

        return DB::transaction(function () use ($account, $info, $parsed, $from, $to, $mismatch, $lines, $existing, $actor, $document) {
            $import = new StatementImport([
                'financial_account_id' => $account->id, 'document_id' => $document?->id, 'format' => $info['extension'] === 'txt' ? 'csv' : ($info['extension'] === 'xml' ? 'ofx' : $info['extension']),
                'status' => StatementImport::PREVIEW, 'period_from' => $from, 'period_to' => $to, 'account_ref' => $parsed['account_ref'],
                'account_mismatch' => $mismatch, 'lines_count' => count($lines), 'duplicates_count' => count($existing),
                'credits_cents' => array_sum(array_filter(array_column($lines, 'amount_cents'), fn ($v) => $v > 0)),
                'debits_cents' => array_sum(array_filter(array_column($lines, 'amount_cents'), fn ($v) => $v < 0)),
                'created_by' => $actor->id,
            ]);
            $import->save();
            foreach ($lines as $l) {
                (new StatementLine([
                    'import_id' => $import->id, 'financial_account_id' => $account->id, 'posted_on' => $l['date'], 'amount_cents' => $l['amount_cents'],
                    'description' => $l['description'], 'reference' => $l['reference'], 'dedupe_key' => $l['dedupe_key'],
                    'duplicate' => isset($existing[$l['dedupe_key']]), 'status' => StatementLine::STAGED,
                ]))->save();
            }
            $this->audit->record('reconciliation.imported', $import, null, ['account' => $account->name, 'lines' => count($lines), 'duplicates' => count($existing), 'format' => $import->format]);

            return $import;
        });
    }

    public function confirm(StatementImport $import, bool $confirmAccount, User $actor): StatementImport
    {
        if ($import->status !== StatementImport::PREVIEW) {
            throw new BusinessRuleException('import_not_preview', 'Esta importação já foi confirmada ou cancelada.', 409);
        }
        if ($import->account_mismatch && ! $confirmAccount) {
            throw new BusinessRuleException('account_mismatch', 'O número da conta no arquivo não confere com o cadastro desta conta. Confira antes de confirmar.', 422);
        }

        try {
            return DB::transaction(function () use ($import, $actor) {
                $locked = StatementImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== StatementImport::PREVIEW) {
                    throw new BusinessRuleException('import_not_preview', 'Esta importação já foi confirmada ou cancelada.', 409);
                }
                StatementLine::query()->where('import_id', $import->id)->where('duplicate', true)->delete();
                StatementLine::query()->where('import_id', $import->id)->where('status', StatementLine::STAGED)->update(['status' => StatementLine::PENDING, 'updated_at' => now()]);
                $locked->forceFill(['status' => StatementImport::CONFIRMED, 'confirmed_by' => $actor->id, 'confirmed_at' => now()])->save();
                $this->audit->record('reconciliation.import_confirmed', $locked, null, ['lines' => $locked->lines_count - $locked->duplicates_count]);

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException('statement_already_imported', 'Outra importação com as mesmas transações foi confirmada antes. Importe de novo para ver a prévia atualizada.', 409);
        }
    }

    public function cancel(StatementImport $import): StatementImport
    {
        if ($import->status !== StatementImport::PREVIEW) {
            throw new BusinessRuleException('import_not_preview', 'Só a prévia pode ser cancelada. Linhas já confirmadas são ignoradas uma a uma, com motivo.', 409);
        }

        return DB::transaction(function () use ($import) {
            StatementLine::query()->where('import_id', $import->id)->delete();
            $import->forceFill(['status' => StatementImport::CANCELLED])->save();
            $doc = $import->document_id !== null ? Document::query()->whereKey($import->document_id)->whereNull('discarded_at')->first() : null;
            if ($doc !== null) {
                $this->documents->discard($doc, 'Importação de extrato cancelada');
            }
            $this->audit->record('reconciliation.import_cancelled', $import, null, null);

            return $import;
        });
    }

    /**
     * Lançamentos de caixa da conta ainda não conferidos (nem estornados).
     *
     * @return Builder<LedgerEntry>
     */
    public function openEntries(FinancialAccount $account): Builder
    {
        return LedgerEntry::query()->where('financial_account_id', $account->id)->where('cash_cents', '!=', 0)
            ->whereNull('reversal_of')->whereNotIn('id', LedgerEntry::query()->whereNotNull('reversal_of')->select('reversal_of'))
            ->whereNotIn('id', ReconciliationMatchEntry::query()->where('active', true)->select('ledger_entry_id'));
    }

    /**
     * Sugestões por valor exato e data próxima. Sempre só sugestão: quem confirma é a pessoa.
     *
     * @param  Collection<int, StatementLine>  $lines
     * @return array<string, list<array{entry_id: string, days: int, confidence: string}>>
     */
    public function suggestions(FinancialAccount $account, Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $min = CarbonImmutable::instance($lines->min('posted_on'))->subDays(self::WINDOW_DAYS)->toDateString();
        $max = CarbonImmutable::instance($lines->max('posted_on'))->addDays(self::WINDOW_DAYS)->toDateString();
        $entries = $this->openEntries($account)->whereBetween('settled_on', [$min, $max])->get(['id', 'cash_cents', 'settled_on']);
        $out = [];
        foreach ($lines as $line) {
            $found = $entries->filter(fn (LedgerEntry $e) => $e->cash_cents === $line->amount_cents && $e->settled_on !== null
                && abs((int) $e->settled_on->diffInDays($line->posted_on, false)) <= self::WINDOW_DAYS)
                ->map(fn (LedgerEntry $e) => ['entry_id' => $e->id, 'days' => abs((int) $e->settled_on?->diffInDays($line->posted_on, false))])
                ->sortBy('days')->values();
            $unique = $found->count() === 1;
            $out[$line->id] = array_values($found->take(3)->map(fn ($f) => $f + ['confidence' => $unique && $f['days'] <= 1 ? 'high' : 'medium'])->all());
        }

        return $out;
    }

    /**
     * Confirma a correspondência. Soma das linhas = soma dos lançamentos; a diferença só entra com
     * justificativa, como lançamento de tarifa/juros (despesa financeira) ou receita financeira.
     *
     * @param  list<string>  $lineIds
     * @param  list<string>  $entryIds
     * @param  array{description: string, unit_id?: string|null}|null  $adjustment
     */
    public function match(FinancialAccount $account, array $lineIds, array $entryIds, ?array $adjustment, ?string $note, User $actor): ReconciliationMatch
    {
        return DB::transaction(function () use ($account, $lineIds, $entryIds, $adjustment, $note, $actor) {
            $lines = StatementLine::query()->whereIn('id', $lineIds)->where('financial_account_id', $account->id)->lockForUpdate()->get();
            if ($lines->count() !== count(array_unique($lineIds)) || $lines->contains(fn (StatementLine $l) => $l->status !== StatementLine::PENDING)) {
                throw new BusinessRuleException('line_not_pending', 'Alguma linha do extrato já foi conferida, ignorada ou não é desta conta.', 409);
            }
            $entries = $this->openEntries($account)->whereIn('id', $entryIds)->lockForUpdate()->get();
            if ($entries->count() !== count(array_unique($entryIds))) {
                throw new BusinessRuleException('entry_not_available', 'Algum lançamento já foi conferido, estornado ou não é desta conta.', 409);
            }
            $linesSum = (int) $lines->sum('amount_cents');
            $entriesSum = (int) $entries->sum('cash_cents');
            $diff = $linesSum - $entriesSum;
            $group = null;
            if ($diff !== 0) {
                if ($adjustment === null || mb_strlen(trim($adjustment['description'])) < 3) {
                    throw new BusinessRuleException('match_unbalanced', 'As somas não batem: diferença de '.Money::format($diff).'. Ajuste a seleção ou lance a diferença como tarifa/juros com justificativa.', 422, null, ['difference_cents' => $diff]);
                }
                $unitId = $account->unit_id ?? ($adjustment['unit_id'] ?? null);
                $unit = $unitId !== null ? Unit::query()->whereKey($unitId)->first() : null;
                if ($unit === null) {
                    throw new BusinessRuleException('unit_required', 'Informe a unidade para lançar a diferença.', 422, ['unit_id' => ['Obrigatório.']]);
                }
                $on = CarbonImmutable::instance($lines->max('posted_on'))->toDateString();
                $created = $this->ledger->manual($unit, [
                    'nature' => $diff < 0 ? 'financial_expense' : 'financial_income', 'amount_cents' => abs($diff), 'occurred_on' => $on, 'settled_on' => $on,
                    'financial_account_id' => $account->id, 'description' => 'Conciliação · '.trim($adjustment['description']),
                ], $actor);
                $cash = collect($created)->first(fn (LedgerEntry $e) => $e->cash_cents !== 0);
                if ($cash === null) {
                    throw new BusinessRuleException('match_unbalanced', 'Não foi possível lançar a diferença.', 422);
                }
                $entries->push($cash);
                $group = $cash->group_id;
            }
            if ($lines->isEmpty() || $entries->isEmpty()) {
                throw new BusinessRuleException('match_empty', 'Escolha ao menos uma linha do extrato e um lançamento (ou lance a diferença).', 422);
            }
            $match = new ReconciliationMatch([
                'financial_account_id' => $account->id, 'lines_cents' => $linesSum, 'entries_cents' => (int) $entries->sum('cash_cents'),
                'adjustment_group_id' => $group, 'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 200) : null, 'created_by' => $actor->id,
            ]);
            $match->save();
            try {
                foreach ($entries as $e) {
                    (new ReconciliationMatchEntry(['match_id' => $match->id, 'ledger_entry_id' => $e->id, 'active' => true]))->save();
                }
            } catch (UniqueConstraintViolationException) {
                throw new BusinessRuleException('entry_not_available', 'Algum lançamento foi conferido por outra pessoa agora. Atualize a tela.', 409);
            }
            StatementLine::query()->whereKey($lines->modelKeys())->update(['status' => StatementLine::MATCHED, 'match_id' => $match->id, 'updated_at' => now()]);
            $this->audit->record('reconciliation.matched', $match, null, [
                'lines' => $lines->count(), 'entries' => $entries->count(), 'amount' => Money::format($linesSum), 'difference' => $diff !== 0 ? Money::format($diff) : null,
            ]);

            return $match;
        });
    }

    public function undo(ReconciliationMatch $match, string $reason, User $actor): ReconciliationMatch
    {
        return DB::transaction(function () use ($match, $reason, $actor) {
            $locked = ReconciliationMatch::query()->whereKey($match->id)->lockForUpdate()->firstOrFail();
            if ($locked->undone_at !== null) {
                throw new BusinessRuleException('match_undone', 'Esta conferência já foi desfeita.', 409);
            }
            StatementLine::query()->where('match_id', $locked->id)->update(['status' => StatementLine::PENDING, 'match_id' => null, 'updated_at' => now()]);
            ReconciliationMatchEntry::query()->where('match_id', $locked->id)->update(['active' => false]);
            if ($locked->adjustment_group_id !== null) {
                $adjustment = LedgerEntry::query()->where('group_id', $locked->adjustment_group_id)->whereNull('reversal_of')->first();
                if ($adjustment !== null) {
                    $this->ledger->reverse($adjustment, 'conferência desfeita: '.$reason);
                }
            }
            $locked->forceFill(['undone_at' => now(), 'undone_by' => $actor->id, 'undo_reason' => $reason])->save();
            $this->audit->record('reconciliation.undone', $locked, null, ['reason' => $reason]);

            return $locked;
        });
    }

    public function ignore(StatementLine $line, ?string $reason): StatementLine
    {
        return DB::transaction(function () use ($line, $reason) {
            $locked = StatementLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($reason !== null) {
                if ($locked->status !== StatementLine::PENDING) {
                    throw new BusinessRuleException('line_not_pending', 'Só linhas pendentes podem ser ignoradas.', 409);
                }
                $locked->forceFill(['status' => StatementLine::IGNORED, 'ignore_reason' => $reason])->save();
            } else {
                if ($locked->status !== StatementLine::IGNORED) {
                    throw new BusinessRuleException('line_not_ignored', 'Esta linha não está ignorada.', 409);
                }
                $locked->forceFill(['status' => StatementLine::PENDING, 'ignore_reason' => null])->save();
            }
            $this->audit->record($reason !== null ? 'reconciliation.line_ignored' : 'reconciliation.line_restored', $locked, null, ['reason' => $reason]);

            return $locked;
        });
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  array<string, mixed>|null  $mapping
     * @return array{account_ref: null, from: string|null, to: string|null, lines: list<array{date: string, amount_cents: int, description: string, reference: string|null}>}
     */
    private function table(array $rows, ?array $mapping): array
    {
        if ($rows === []) {
            throw new BusinessRuleException('statement_empty', 'Nenhum lançamento encontrado no arquivo.', 422);
        }
        $int = fn (string $k): ?int => isset($mapping[$k]) && is_numeric($mapping[$k]) ? (int) $mapping[$k] : null;
        $date = $int('date');
        $description = $int('description');
        $amount = $int('amount');
        $debit = $int('debit');
        $credit = $int('credit');
        if ($mapping === null || $date === null || $description === null || ($amount === null && $debit === null && $credit === null)) {
            throw new BusinessRuleException('mapping_required', 'Escolha as colunas de data, descrição e valor (ou débito/crédito).', 422, null, [
                'headers' => $rows[0], 'sample' => array_slice($rows, 1, 5), 'guess' => StatementParser::guess($rows[0]),
            ]);
        }

        return StatementParser::table($rows, [
            'has_header' => filter_var($mapping['has_header'] ?? true, FILTER_VALIDATE_BOOL), 'date_format' => (string) ($mapping['date_format'] ?? 'd/m/Y'),
            'date' => $date, 'description' => $description, 'amount' => $amount, 'debit' => $debit, 'credit' => $credit, 'reference' => $int('reference'),
        ]);
    }
}
