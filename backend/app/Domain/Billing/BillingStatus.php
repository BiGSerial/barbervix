<?php

namespace App\Domain\Billing;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * Situação de pagamento de uma barbearia (1.38, S). Calculada só aqui; telas e bloqueio usam este
 * resultado. Base: a cobrança em aberto mais antiga já vencida.
 */
final readonly class BillingStatus
{
    public const DEMO = 'demo';

    public const NO_PLAN = 'no_plan';

    public const CURRENT = 'current';

    public const OVERDUE = 'overdue';

    public const WARNING = 'warning';

    public const READ_ONLY = 'read_only';

    private function __construct(
        public string $state,
        public ?CarbonImmutable $oldestDue = null,
        public int $daysOverdue = 0,
        public ?CarbonImmutable $readOnlyOn = null,
        public int $overdueCents = 0,
        public ?CarbonImmutable $graceUntil = null,
    ) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('billing.timezone'))->startOfDay();
    }

    public static function of(Organization $organization, ?CarbonImmutable $today = null): self
    {
        if ($organization->demo) {
            return new self(self::DEMO);
        }
        $subscription = Subscription::query()->where('organization_id', $organization->id)->first();
        $today ??= self::today();
        $overdue = Invoice::query()->where('organization_id', $organization->id)->where('status', Invoice::OPEN)
            ->where('due_on', '<', $today->toDateString())->orderBy('due_on')->get(['due_on', 'amount_cents']);
        if ($overdue->isEmpty()) {
            return new self($subscription === null ? self::NO_PLAN : self::CURRENT);
        }

        $oldest = CarbonImmutable::parse($overdue->first()->due_on->toDateString(), (string) config('billing.timezone'));
        $days = (int) $oldest->diffInDays($today);
        $readOnlyOn = $oldest->addDays((int) config('billing.read_only_after_days'));
        $grace = $subscription?->grace_until !== null
            ? CarbonImmutable::parse($subscription->grace_until->toDateString(), (string) config('billing.timezone')) : null;
        $inGrace = $grace !== null && $grace->greaterThanOrEqualTo($today);

        $state = match (true) {
            $inGrace => self::OVERDUE, // S4
            $days >= (int) config('billing.read_only_after_days') => self::READ_ONLY,
            $days >= (int) config('billing.warn_after_days') => self::WARNING,
            default => self::OVERDUE,
        };
        if ($inGrace && $grace->addDay()->greaterThan($readOnlyOn)) {
            $readOnlyOn = $grace->addDay();
        }

        return new self($state, $oldest, $days, $readOnlyOn, (int) $overdue->sum('amount_cents'), $inGrace ? $grace : null);
    }

    public function readOnly(): bool
    {
        return $this->state === self::READ_ONLY;
    }

    /** @return array{0: string, 1: 'neutral'|'success'|'warn'|'danger'|'brand'} rótulo e tom para o painel */
    public function label(): array
    {
        return match ($this->state) {
            self::DEMO => ['Demonstração', 'brand'],
            self::NO_PLAN => ['Sem plano', 'neutral'],
            self::CURRENT => ['Em dia', 'success'],
            self::OVERDUE => [$this->graceUntil !== null
                ? 'Prazo extra até '.$this->graceUntil->format('d/m')
                : 'Vencida há '.$this->daysOverdue.' '.($this->daysOverdue === 1 ? 'dia' : 'dias'), 'warn'],
            self::WARNING => ['Aviso enviado · '.$this->daysOverdue.' dias', 'warn'],
            default => ['Só leitura', 'danger'],
        };
    }

    /**
     * Aviso dentro do sistema da barbearia (S6): só em aviso ou só leitura; dono vê o aviso, todos
     * veem o só leitura. Sem valor.
     *
     * @return array{state: string, title: string, message: string, read_only: bool}|null
     */
    public function notice(bool $isOwner): ?array
    {
        if ($this->state === self::WARNING && $isOwner) {
            return ['state' => $this->state, 'title' => 'Mensalidade em aberto',
                'message' => 'A mensalidade do BarberVix venceu em '.$this->oldestDue?->format('d/m/Y').'. Regularize até '
                    .$this->readOnlyOn?->subDay()->format('d/m/Y').' para a barbearia não ficar só para consulta. Fale com a BarberVix.',
                'read_only' => false];
        }
        if ($this->state === self::READ_ONLY) {
            return ['state' => $this->state, 'title' => 'Barbearia só para consulta',
                'message' => $isOwner
                    ? 'A mensalidade do BarberVix está em aberto desde '.$this->oldestDue?->format('d/m/Y').'. Dá para consultar tudo, mas não para criar ou alterar. Fale com a BarberVix para regularizar.'
                    : 'O sistema está só para consulta no momento. Fale com o responsável pela barbearia.',
                'read_only' => true];
        }

        return null;
    }
}
