<?php

namespace App\Actions\Cash;

use App\Actions\Offline\ManageOffline;
use App\Audit\AuditLogger;
use App\Domain\Cash\CashAccess;
use App\Domain\Cash\CashLedger;
use App\Domain\Cash\PaymentPlan;
use App\Domain\Commission\CommissionLedger;
use App\Domain\Ledger\LedgerPostings;
use App\Domain\Receivables\ReceivableBook;
use App\Exceptions\BusinessRuleException;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\CashSessionCount;
use App\Models\CheckoutAttempt;
use App\Models\Payment;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Realtime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Caixa: abertura, reforço/sangria, pagamento, estorno e fechamento (regras F1–F17). */
final class ManageCash
{
    public const MAX_AMOUNT_CENTS = 1_000_000;

    public function __construct(private readonly AuditLogger $audit, private readonly CashAccess $access) {}

    public static function openSession(Unit $unit): ?CashSession
    {
        return CashSession::query()->where('unit_id', $unit->id)->where('status', CashSession::OPEN)->first();
    }

    public function open(Unit $unit, int $openingCents): CashSession
    {
        $this->assertOperate($unit);
        $current = self::openSession($unit);
        if ($current !== null) {
            throw $this->alreadyOpen($current);
        }
        try {
            return DB::transaction(function () use ($unit, $openingCents) {
                $session = CashSession::create([
                    'unit_id' => $unit->id, 'status' => CashSession::OPEN, 'opening_cents' => $openingCents,
                    'opened_by' => auth()->id(), 'opened_at' => now(),
                ]);
                $this->audit->record('cash.opened', $session, null, ['opening' => Money::format($openingCents)], $unit->id);

                return $session;
            });
        } catch (UniqueConstraintViolationException) {
            // Duas aberturas simultâneas: o índice único segura a segunda (F1).
            throw $this->alreadyOpen(self::openSession($unit));
        }
    }

    /** @param  bool  $ledger  false quando quem chama já lança o fato (ex.: conta paga com dinheiro da gaveta) */
    public function movement(CashSession $session, string $kind, int $amountCents, string $reason, bool $ledger = true): CashMovement
    {
        $this->assertOperate($session->unit);

        return DB::transaction(function () use ($session, $kind, $amountCents, $reason, $ledger) {
            $locked = $this->lockOpen($session);
            if ($kind === 'withdrawal' && $amountCents > CashLedger::expectedCash($locked)) {
                throw new BusinessRuleException('insufficient_cash', 'A sangria passa do dinheiro esperado na gaveta ('.Money::format(max(0, CashLedger::expectedCash($locked))).').', 422,
                    ['amount_cents' => ['Valor maior que o dinheiro do caixa.']]);
            }
            $movement = CashMovement::create(['cash_session_id' => $locked->id, 'kind' => $kind, 'amount_cents' => $amountCents, 'reason' => $reason, 'created_by' => auth()->id(), 'created_at' => now()]);
            $this->audit->record($kind === 'supply' ? 'cash.supply' : 'cash.withdrawal', $locked, null, ['amount' => Money::format($amountCents), 'reason' => $reason], $locked->unit_id);
            if ($ledger) {
                app(LedgerPostings::class)->cashMovement($movement, $locked->unit); // 1.24b
            }

            return $movement;
        });
    }

    /**
     * Registra a forma informada pelo caixa e marca a comanda como paga (F3–F9).
     *
     * @param  list<array{method_id: string, amount_cents: int, received_cents?: int|null, reference?: string|null}>  $parts
     */
    public function pay(Tab $tab, int $version, string $requestId, array $parts, bool $confirmedByProvider = false): Tab
    {
        // Repetição do mesmo pedido (F9).
        $previous = Tab::query()->where('paid_request_id', $requestId)->first();
        if ($previous !== null) {
            if ($previous->id !== $tab->id) {
                throw new BusinessRuleException('duplicate_request', 'Este pedido já foi usado em outra comanda.', 409);
            }

            return $tab->refresh();
        }
        // baixa confirmada pela operadora (webhook/autoatendimento) não tem operador logado; o pedido vem da tentativa
        if (! $confirmedByProvider) {
            $this->assertOperate($tab->unit);
        }
        $pending = CheckoutAttempt::pendingFor($tab->id);
        if ($pending !== null && $pending->settle_request_id !== $requestId) {
            throw new BusinessRuleException('checkout_in_progress', 'Há uma cobrança externa aguardando nesta comanda. Cancele-a antes de receber no caixa.', 409);
        }

        return DB::transaction(function () use ($tab, $version, $requestId, $parts) {
            $locked = $this->lockTab($tab, $version);
            if ($locked->status !== Tab::CLOSED) {
                throw new BusinessRuleException('tab_not_payable', $locked->status === Tab::OPEN
                    ? 'Feche a comanda antes de receber.' : 'Esta comanda está '.mb_strtolower(Tab::statusLabel($locked->status)).'.', 409);
            }
            $session = $this->currentSession($locked->unit);
            $plan = PaymentPlan::build($locked, $parts);
            $plan->assertValid();

            $created = [];
            foreach ($plan->parts as $part) {
                $created[] = Payment::create([
                    'unit_id' => $locked->unit_id, 'cash_session_id' => $session->id, 'tab_id' => $locked->id,
                    'payment_method_id' => $part['method']->id, 'method_name' => $part['method']->name, 'method_kind' => $part['method']->kind,
                    'kind' => 'payment', 'amount_cents' => $part['amount_cents'], 'received_cents' => $part['received_cents'],
                    'change_cents' => $part['change_cents'], 'reference' => $part['reference'], 'request_id' => $requestId,
                    'due_on' => $part['due_on'], 'created_by' => auth()->id(), 'created_at' => now(),
                ]);
                app(ReceivableBook::class)->fromPayment(end($created), $locked, $locked->unit, $part['method']); // 1.24: cartão a cair e fiado
            }
            // Total zero (F7) não gera linha de pagamento; o pedido fica na comanda para a repetição ser reconhecida.
            $locked->forceFill(['status' => Tab::PAID, 'paid_at' => now(), 'paid_by' => auth()->id(), 'paid_total_cents' => $plan->total,
                'paid_request_id' => $requestId, 'version' => $locked->version + 1])->save();
            CommissionLedger::recordPayment($locked, $session); // C10
            app(LedgerPostings::class)->tabPaid($locked, $requestId, $created); // 1.24b: receita, custo e recebimento
            $this->audit->record('tab.paid', $locked, null, [
                'total' => Money::format($plan->total),
                'methods' => implode(', ', array_map(fn ($p) => $p['method']->name.' '.Money::format($p['amount_cents']), $plan->parts)) ?: 'Sem valor',
                'change' => Money::format($plan->change),
            ], $locked->unit_id);
            Realtime::changed($locked->unit_id, 'queue');

            return $locked;
        });
    }

    /** Estorno (F11, F12): linhas negativas no caixa aberto; a comanda volta a aguardar pagamento. */
    public function refund(Tab $tab, int $version, string $requestId, string $reason): Tab
    {
        if (! $this->access->canManage($tab->unit)) {
            throw new BusinessRuleException('forbidden', 'Estorno exige permissão da gerência.', 403);
        }

        return DB::transaction(function () use ($tab, $version, $requestId, $reason) {
            $locked = $this->lockTab($tab, $version);
            if ($locked->status !== Tab::PAID) {
                throw new BusinessRuleException('tab_not_paid', 'Só comanda paga pode ser estornada.', 409);
            }
            $session = $this->currentSession($locked->unit);
            $originals = Payment::query()->where('tab_id', $locked->id)->where('kind', 'payment')
                ->whereNotIn('id', Payment::query()->whereNotNull('reversal_of')->select('reversal_of'))->get();
            $reversals = [];
            foreach ($originals as $original) {
                $reversals[] = Payment::create([
                    'unit_id' => $locked->unit_id, 'cash_session_id' => $session->id, 'tab_id' => $locked->id,
                    'payment_method_id' => $original->payment_method_id, 'method_name' => $original->method_name, 'method_kind' => $original->method_kind,
                    'kind' => 'reversal', 'amount_cents' => -$original->amount_cents, 'change_cents' => 0, 'reversal_of' => $original->id,
                    'request_id' => $requestId, 'reason' => $reason, 'created_by' => auth()->id(), 'created_at' => now(),
                ]);
            }
            CommissionLedger::reversePayment($locked, $session); // C12
            app(LedgerPostings::class)->tabRefunded($locked, (string) $locked->paid_request_id, $reversals, $reason); // 1.24b
            $total = (int) $locked->paid_total_cents;
            $locked->forceFill(['status' => Tab::CLOSED, 'paid_at' => null, 'paid_by' => null, 'paid_total_cents' => null, 'paid_request_id' => null, 'version' => $locked->version + 1])->save();
            $this->audit->record('tab.refunded', $locked, ['status' => Tab::statusLabel(Tab::PAID), 'total' => Money::format($total)],
                ['status' => Tab::statusLabel(Tab::CLOSED), 'reason' => $reason], $locked->unit_id);
            Realtime::changed($locked->unit_id, 'queue');

            return $locked;
        });
    }

    /**
     * Fechamento cego e idempotente (F13–F16).
     *
     * @param  array<string, array{informed_cents: int, justification?: string|null}>  $counts  por forma
     */
    public function close(CashSession $session, string $requestId, array $counts): CashSession
    {
        if ($session->status === CashSession::CLOSED) {
            if ($session->close_request_id === $requestId) {
                return $session;
            }
            throw new BusinessRuleException('cash_already_closed', 'Este caixa já foi fechado.', 409);
        }
        if (! $this->access->canClose($session)) {
            throw new BusinessRuleException('forbidden', 'Só quem abriu o caixa ou a gerência pode fechá-lo.', 403);
        }
        if (ManageOffline::hasPendingReview($session->unit_id)) {
            // O13: nada registrado offline fica sem revisão quando o caixa fecha.
            throw new BusinessRuleException('offline_review_pending', 'Há registros offline aguardando revisão da gerência nesta unidade. Resolva-os antes de fechar o caixa.', 409);
        }

        return DB::transaction(function () use ($session, $requestId, $counts) {
            $locked = $this->lockOpen($session);
            $rows = CashLedger::expected($locked);
            $errors = [];
            $result = [];
            foreach ($rows as $row) {
                $id = $row['method']->id;
                if (! array_key_exists($id, $counts)) {
                    $errors["counts.$id.informed_cents"][] = 'Informe o valor de '.$row['method']->name.'.';

                    continue;
                }
                $informed = (int) $counts[$id]['informed_cents'];
                $difference = $informed - $row['expected_cents'];
                $justification = trim((string) ($counts[$id]['justification'] ?? ''));
                if ($difference !== 0 && mb_strlen($justification) < 3) {
                    $errors["counts.$id.justification"][] = 'Explique a diferença em '.$row['method']->name.'.';
                }
                $result[] = [$row, $informed, $difference, $justification === '' ? null : $justification];
            }
            if ($errors !== []) {
                // Só diz ONDE há diferença, sem revelar o valor esperado (conferência cega).
                throw new BusinessRuleException('justification_required', 'Há diferença em alguma forma. Confira a contagem ou justifique.', 422, $errors);
            }
            $summary = [];
            foreach ($result as [$row, $informed, $difference, $justification]) {
                CashSessionCount::create([
                    'cash_session_id' => $locked->id, 'payment_method_id' => $row['method']->id, 'method_name' => $row['method']->name,
                    'method_kind' => $row['method']->kind, 'expected_cents' => $row['expected_cents'], 'informed_cents' => $informed,
                    'difference_cents' => $difference, 'justification' => $justification,
                ]);
                $summary[$row['method']->name] = $difference === 0 ? 'sem diferença' : 'diferença '.Money::format($difference);
            }
            $locked->forceFill(['status' => CashSession::CLOSED, 'closed_by' => auth()->id(), 'closed_at' => now(), 'close_request_id' => $requestId])->save();
            CommissionLedger::release($locked); // C11
            $this->audit->record('cash.closed', $locked, null, $summary, $locked->unit_id);

            return $locked;
        });
    }

    public function currentSession(Unit $unit): CashSession
    {
        $session = CashSession::query()->where('unit_id', $unit->id)->where('status', CashSession::OPEN)->lockForUpdate()->first();
        if ($session === null) {
            throw new BusinessRuleException('cash_closed', 'Abra o caixa da unidade para registrar pagamentos.', 409);
        }

        return $session;
    }

    private function lockOpen(CashSession $session): CashSession
    {
        /** @var CashSession $locked */
        $locked = CashSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== CashSession::OPEN) {
            throw new BusinessRuleException('cash_already_closed', 'Este caixa já foi fechado.', 409);
        }
        $locked->setRelation('unit', $session->unit);

        return $locked;
    }

    private function lockTab(Tab $tab, int $version): Tab
    {
        /** @var Tab $locked */
        $locked = Tab::query()->whereKey($tab->id)->lockForUpdate()->firstOrFail();
        if ($locked->version !== $version) {
            throw new BusinessRuleException('tab_changed', 'Outra pessoa alterou esta comanda. Confira os dados atualizados.', 409, [], ['version' => $locked->version]);
        }
        $locked->setRelation('unit', $tab->unit);
        $locked->load('items');

        return $locked;
    }

    private function assertOperate(Unit $unit): void
    {
        if (! $this->access->canOperate($unit)) {
            throw new BusinessRuleException('forbidden', 'Você não tem permissão para operar o caixa.', 403);
        }
    }

    private function alreadyOpen(?CashSession $current): BusinessRuleException
    {
        $who = $current?->opener?->name;

        return new BusinessRuleException('cash_already_open', 'Já existe um caixa aberto nesta unidade'.($who ? " (aberto por {$who})" : '').'.', 409);
    }
}
