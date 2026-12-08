<?php

namespace App\Actions\Services;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceSupply;
use Illuminate\Support\Facades\DB;

/** Grava a ficha técnica inteira do serviço (1.16, F8–F9). */
final class SaveServiceSupplies
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<array{product_id: string, mode: string, quantity_milli: int|null, yield_count: int|null}>  $rows  validados
     */
    public function __invoke(Service $service, array $rows): Service
    {
        return DB::transaction(function () use ($service, $rows) {
            /** @var Service $locked */
            $locked = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            $current = ServiceSupply::query()->with('product')->where('service_id', $locked->id)->orderBy('position')->get();
            $before = self::snapshot($current);
            $kept = $current->pluck('product_id')->all();

            $ids = array_column($rows, 'product_id');
            $products = Product::query()->whereIn('id', $ids)->get()->keyBy('id');
            foreach ($rows as $i => $row) {
                $product = $products->get($row['product_id']);
                // F9: produto desativado só continua se já estava no kit.
                if ($product === null || ($product->status !== Product::ACTIVE && ! in_array($product->id, $kept, true))) {
                    throw new BusinessRuleException('product_unavailable', 'Produto inativo ou não encontrado.', 422, ["items.$i.product_id" => ['Produto indisponível.']]);
                }
            }

            ServiceSupply::query()->where('service_id', $locked->id)->delete();
            foreach ($rows as $position => $row) {
                ServiceSupply::create([
                    'service_id' => $locked->id, 'product_id' => $row['product_id'], 'mode' => $row['mode'],
                    'quantity_milli' => $row['mode'] === ServiceSupply::QUANTITY ? $row['quantity_milli'] : null,
                    'yield_count' => $row['mode'] === ServiceSupply::YIELD ? $row['yield_count'] : null,
                    'position' => $position,
                ]);
            }

            $after = self::snapshot(ServiceSupply::query()->with('product')->where('service_id', $locked->id)->orderBy('position')->get());
            if ($before !== $after) {
                $this->audit->record('service.supplies_updated', $locked, ['supplies' => $before], ['supplies' => $after]);
            }

            return $locked;
        });
    }

    /**
     * @param  iterable<ServiceSupply>  $supplies
     * @return list<string>
     */
    private static function snapshot(iterable $supplies): array
    {
        $out = [];
        foreach ($supplies as $s) {
            $out[] = $s->product->name.': '.$s->usageLabel();
        }

        return $out;
    }
}
