<?php

namespace App\Domain\Cash;

use App\Domain\Tabs\TabTotals;
use App\Exceptions\BusinessRuleException;
use App\Models\PaymentMethod;
use App\Models\Tab;
use App\Support\Money;

/**
 * Partes de um pagamento validadas contra o total da comanda (regras F4–F7).
 * Usado na prévia (F10) e no registro: a tela nunca calcula troco nem soma.
 */
final class PaymentPlan
{
    public const MAX_PARTS = 5;

    public const MAX_CHANGE_CENTS = 100_000;

    /**
     * @param  list<array{method: PaymentMethod, amount_cents: int, received_cents: int|null, change_cents: int, reference: string|null}>  $parts
     * @param  array<string, list<string>>  $errors
     */
    private function __construct(
        public readonly int $total,
        public readonly array $parts,
        public readonly int $paid,
        public readonly int $change,
        public readonly array $errors,
    ) {}

    public function remaining(): int
    {
        return $this->total - $this->paid;
    }

    public function isValid(): bool
    {
        return $this->errors === [] && $this->remaining() === 0;
    }

    /**
     * @param  list<array{method_id: string, amount_cents: int, received_cents?: int|null, reference?: string|null}>  $input
     */
    public static function build(Tab $tab, array $input): self
    {
        $total = TabTotals::of($tab)->total;
        $methods = PaymentMethod::query()->where('unit_id', $tab->unit_id)->where('active', true)->get()->keyBy('id');
        $errors = [];
        $parts = [];
        $paid = $change = 0;
        $cashParts = 0;

        if (count($input) > self::MAX_PARTS) {
            $errors['parts'][] = 'No máximo '.self::MAX_PARTS.' formas por pagamento.';
        }
        if ($total === 0 && $input !== []) {
            $errors['parts'][] = 'Comanda sem valor a pagar: confirme sem formas de pagamento.';
        }
        foreach ($input as $i => $part) {
            $method = $methods->get($part['method_id']);
            if (! $method instanceof PaymentMethod) {
                $errors["parts.$i.method_id"][] = 'Forma de pagamento inválida ou desativada.';

                continue;
            }
            $amount = (int) $part['amount_cents'];
            if ($amount <= 0) {
                $errors["parts.$i.amount_cents"][] = 'Informe um valor maior que zero.';
            }
            $received = isset($part['received_cents']) ? (int) $part['received_cents'] : null;
            $partChange = 0;
            if ($method->kind === 'cash') {
                $cashParts++;
                if ($received !== null) {
                    if ($received < $amount) {
                        $errors["parts.$i.received_cents"][] = 'O valor recebido é menor que o valor em dinheiro.';
                    } elseif ($received - $amount > self::MAX_CHANGE_CENTS) {
                        $errors["parts.$i.received_cents"][] = 'Troco acima de '.Money::format(self::MAX_CHANGE_CENTS).'. Confira o valor recebido.';
                    } else {
                        $partChange = $received - $amount;
                    }
                }
            } elseif ($received !== null) {
                $errors["parts.$i.received_cents"][] = 'Valor recebido e troco só existem no dinheiro.';
            }
            $reference = self::reference($part['reference'] ?? null, $i, $errors);
            $paid += max(0, $amount);
            $change += $partChange;
            $parts[] = ['method' => $method, 'amount_cents' => $amount, 'received_cents' => $method->kind === 'cash' ? ($received ?? $amount) : null,
                'change_cents' => $partChange, 'reference' => $reference];
        }
        if ($cashParts > 1) {
            $errors['parts'][] = 'Use uma única parte em dinheiro.';
        }

        return new self($total, $parts, $paid, $change, $errors);
    }

    /** Lança o erro de regra correspondente, se houver (F4). */
    public function assertValid(): void
    {
        if ($this->errors !== []) {
            throw new BusinessRuleException('invalid_payment', 'Confira as formas de pagamento.', 422, $this->errors);
        }
        if ($this->remaining() !== 0) {
            $diff = $this->remaining();
            throw new BusinessRuleException('amount_mismatch',
                $diff > 0 ? 'Faltam '.Money::format($diff).' para fechar o total de '.Money::format($this->total).'.'
                    : 'As formas somam '.Money::format(-$diff).' a mais que o total de '.Money::format($this->total).'.',
                422, [], ['total_cents' => $this->total, 'remaining_cents' => $diff]);
        }
    }

    /** @param  array<string, list<string>>  $errors */
    private static function reference(?string $value, int $i, array &$errors): ?string
    {
        $value = $value === null ? null : trim($value);
        if ($value === null || $value === '') {
            return null;
        }
        // Nunca guardar número de cartão (F6): 12+ dígitos é recusado.
        if (preg_match_all('/\d/', $value) >= 12) {
            $errors["parts.$i.reference"][] = 'Isto parece um número de cartão. Informe só o NSU ou os últimos dígitos.';

            return null;
        }
        if (! preg_match('/^[\pL\d\- ]{1,20}$/u', $value)) {
            $errors["parts.$i.reference"][] = 'Use até 20 letras ou números.';

            return null;
        }

        return $value;
    }
}
