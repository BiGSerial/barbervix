<?php

namespace App\Domain\Agenda;

use App\Exceptions\BusinessRuleException;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;

/**
 * Serviços escolhidos, resolvidos para uma unidade e um profissional:
 * preço efetivo da unidade e duração do profissional (regras D2, D4).
 */
final class ServiceSelection
{
    public const MAX_ITEMS = 5;

    /**
     * @param  list<array{service_id: string, name: string, price_cents: int, base_duration: int, buffer_min: int}>  $items
     */
    private function __construct(public readonly array $items) {}

    /** @param  list<string>  $serviceIds */
    public static function resolve(Unit $unit, array $serviceIds): self
    {
        $ids = array_values(array_unique($serviceIds));
        if ($ids === []) {
            throw new BusinessRuleException('services_required', 'Escolha ao menos um serviço.');
        }
        if (count($ids) > self::MAX_ITEMS) {
            throw new BusinessRuleException('too_many_services', 'No máximo '.self::MAX_ITEMS.' serviços por agendamento.');
        }

        $services = Service::query()->whereKey($ids)->where('status', 'active')->get()->keyBy('id');
        $unitPrices = DB::table('service_unit')->where('unit_id', $unit->id)->whereIn('service_id', $ids)->pluck('price_cents', 'service_id');

        $items = [];
        foreach ($ids as $id) {
            $service = $services->get($id);
            if (! $service instanceof Service || ! $unitPrices->has($id)) {
                throw new BusinessRuleException('service_not_offered', 'Algum serviço escolhido não está disponível nesta unidade.');
            }
            $own = $unitPrices->get($id);
            $items[] = [
                'service_id' => $service->id,
                'name' => $service->name,
                'price_cents' => $own === null ? $service->price_cents : (int) $own,
                'base_duration' => $service->duration_min,
                'buffer_min' => $service->buffer_min,
            ];
        }

        return new self($items);
    }

    /**
     * IDs dos serviços.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return array_column($this->items, 'service_id');
    }

    /**
     * Durações do profissional; null se ele não faz algum dos serviços.
     *
     * @return list<array{service_id: string, name: string, price_cents: int, duration_min: int, buffer_min: int}>|null
     */
    public function forProfessional(Professional $professional): ?array
    {
        $own = DB::table('professional_service')->where('professional_id', $professional->id)
            ->whereIn('service_id', $this->ids())->pluck('duration_min', 'service_id');
        $out = [];
        foreach ($this->items as $item) {
            if (! $own->has($item['service_id'])) {
                return null;
            }
            $custom = $own->get($item['service_id']);
            $out[] = [
                'service_id' => $item['service_id'],
                'name' => $item['name'],
                'price_cents' => $item['price_cents'],
                'duration_min' => $custom === null ? $item['base_duration'] : (int) $custom,
                'buffer_min' => $item['buffer_min'],
            ];
        }

        return $out;
    }

    public function totalCents(): int
    {
        return array_sum(array_column($this->items, 'price_cents'));
    }
}
