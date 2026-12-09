<?php

namespace App\Domain\Commission;

use App\Models\CommissionEntry;
use App\Models\CommissionPayout;
use App\Models\ProfessionalConsumption;
use App\Support\Money;
use Carbon\CarbonImmutable;

/** "Meus ganhos": resumo do mês de um profissional (1.14, R17). */
final class Earnings
{
    /** @return array<string, mixed> */
    public static function month(string $professionalId, string $month): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $from = $start->toDateString();
        $to = $start->endOfMonth()->toDateString();

        $entries = CommissionEntry::query()->where('professional_id', $professionalId)->where('status', '!=', CommissionEntry::CANCELLED)
            ->whereBetween('business_date', [$from, $to])->orderBy('business_date')->get(['business_date', 'base_cents', 'amount_cents', 'status', 'reversal_of']);
        $services = $entries->whereNull('reversal_of');
        $payouts = CommissionPayout::query()->with('unit')->where('professional_id', $professionalId)
            ->where(fn ($q) => $q->whereBetween('paid_on', [$from, $to])->orWhere('status', CommissionPayout::PENDING))
            ->orderByDesc('issued_at')->get();
        $sum = fn (iterable $rows, string $field) => (int) collect($rows)->sum($field);
        $card = fn (string $label, int $cents, ?string $hint = null) => ['label' => $label, 'value' => Money::format($cents), 'cents' => $cents, 'hint' => $hint];

        $consumption = ProfessionalConsumption::query()->where('professional_id', $professionalId)->where('charged', true)->where('status', '!=', ProfessionalConsumption::CANCELLED)
            ->whereBetween('business_date', [$from, $to])->sum('total_cents');
        $received = (int) $payouts->filter(fn (CommissionPayout $p) => $p->status === CommissionPayout::SIGNED && $p->paid_on->toDateString() >= $from && $p->paid_on->toDateString() <= $to)->sum('net_cents');
        $awaiting = (int) $payouts->where('status', CommissionPayout::PENDING)->sum('net_cents');

        return [
            'month' => $month,
            'month_label' => ucfirst($start->translatedFormat('F \d\e Y')),
            'services' => $services->count(),
            'cards' => [
                $card('Produção', $sum($services, 'base_cents'), 'Valor dos serviços que você fez'),
                $card('Comissão prevista', $sum($entries->where('status', CommissionEntry::EXPECTED), 'amount_cents'), 'Caixa ainda aberto'),
                $card('Comissão liberada', $sum($entries->where('status', CommissionEntry::RELEASED), 'amount_cents'), 'Caixa fechado'),
                $card('Recebido', $received, 'Recibos assinados no mês'),
                $card('Aguardando assinatura', $awaiting, 'Recibos para você conferir'),
                $card('Consumo do mês', (int) $consumption, 'Descontado no próximo acerto'),
            ],
            'days' => $entries->groupBy(fn (CommissionEntry $e) => $e->business_date->toDateString())->map(fn ($rows, $date) => [
                'date' => $date, 'date_label' => ucfirst(CarbonImmutable::parse($date)->translatedFormat('D, d/m')),
                'services' => $rows->whereNull('reversal_of')->count(),
                'base_label' => Money::format((int) $rows->whereNull('reversal_of')->sum('base_cents')),
                'commission_label' => Money::format((int) $rows->sum('amount_cents')),
            ])->sortByDesc('date')->values()->all(),
            'payout_ids' => $payouts->modelKeys(),
            'payouts' => $payouts,
        ];
    }
}
