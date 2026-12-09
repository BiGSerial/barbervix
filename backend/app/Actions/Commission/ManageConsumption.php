<?php

namespace App\Actions\Commission;

use App\Audit\AuditLogger;
use App\Domain\Agenda\Availability;
use App\Domain\Products\Pricing;
use App\Domain\Products\StockLedger;
use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\ProfessionalConsumption;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Lançar e cancelar o consumo do profissional (1.15, K1–K7). Quem pode é checado no controller. */
final class ManageConsumption
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data */
    public function create(Unit $unit, string $professionalId, array $data, User $actor): ProfessionalConsumption
    {
        if (! empty($data['id'])) {
            $repeat = ProfessionalConsumption::query()->whereKey((string) $data['id'])->first();
            if ($repeat !== null) {
                return $repeat; // repetição do mesmo lançamento (K5)
            }
        }
        $professional = Availability::professionalsOf($unit, $professionalId)[0]
            ?? throw new BusinessRuleException('professional_unavailable', 'Escolha um profissional ativo desta unidade.', 422, ['professional_id' => ['Profissional inválido.']]);
        $product = Product::query()->whereKey((string) ($data['product_id'] ?? ''))->where('status', Product::ACTIVE)->first()
            ?? throw new BusinessRuleException('product_inactive', 'Produto não encontrado ou inativo.', 422, ['product_id' => ['Produto inválido.']]);
        // 1.20b (R1–R2): o produto diz se a retirada é cobrada ou é material da barbearia.
        $charged = $product->staff_withdrawal === Product::CHARGED;
        $price = $charged ? Pricing::staffPrice($product, $this->context->organization())['cents'] : 0;
        if ($price === null) {
            throw new BusinessRuleException('cost_required', "Cadastre o custo de {$product->name} para cobrar a retirada.", 422, ['product_id' => ['Sem custo cadastrado.']]);
        }
        $quantity = (int) $data['quantity'];

        return DB::transaction(function () use ($unit, $professional, $product, $quantity, $data, $actor, $charged, $price) {
            $now = CarbonImmutable::now();
            $consumption = new ProfessionalConsumption([
                'unit_id' => $unit->id, 'professional_id' => $professional->id, 'product_id' => $product->id, 'product_name' => $product->name,
                // Preço para a equipe: valor fixo do produto ou regra da barbearia (1.20, R9). Normal e custo ficam copiados (R10).
                'quantity' => $quantity, 'unit_price_cents' => $price, 'charged' => $charged,
                'regular_price_cents' => $product->price_cents ?? 0, 'unit_cost_cents' => $product->cost_cents, 'total_cents' => $price * $quantity,
                'consumed_at' => $now, 'business_date' => $now->setTimezone($unit->timezone)->toDateString(),
                'status' => ProfessionalConsumption::OPEN, 'created_by' => $actor->id,
            ]);
            if (! empty($data['id'])) {
                $consumption->id = (string) $data['id'];
            }
            $consumption->save();
            StockLedger::move($product, $unit->id, StockMovement::STAFF_USE, -$quantity, ['reason' => ($charged ? 'Consumo de ' : 'Retirada de material: ').$professional->display_name]);
            $this->audit->record('consumption.created', $consumption, null, [
                'professional' => $professional->display_name, 'product' => $product->name, 'quantity' => $quantity, 'total' => Money::format($consumption->total_cents),
                'charged' => $charged ? 'Cobrado' : 'Material da barbearia',
            ], $unit->id);

            return $consumption;
        });
    }

    public function cancel(ProfessionalConsumption $consumption, string $reason, User $actor): ProfessionalConsumption
    {
        return DB::transaction(function () use ($consumption, $reason, $actor) {
            $locked = ProfessionalConsumption::query()->with('professional')->whereKey($consumption->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ProfessionalConsumption::SETTLED) {
                throw new BusinessRuleException('consumption_settled', 'Este consumo já foi descontado num recibo e não pode ser cancelado.', 409);
            }
            if ($locked->status !== ProfessionalConsumption::OPEN) {
                throw new BusinessRuleException('invalid_status', 'Este consumo já está cancelado.', 409);
            }
            $locked->forceFill(['status' => ProfessionalConsumption::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason])->save();
            $product = Product::query()->whereKey($locked->product_id)->firstOrFail();
            StockLedger::move($product, $locked->unit_id, StockMovement::STAFF_RETURN, $locked->quantity, ['reason' => 'Consumo cancelado: '.$reason]);
            $this->audit->record('consumption.cancelled', $locked, ['status' => ProfessionalConsumption::statusLabel(ProfessionalConsumption::OPEN)], [
                'status' => ProfessionalConsumption::statusLabel(ProfessionalConsumption::CANCELLED), 'professional' => $locked->professional->display_name,
                'product' => $locked->product_name, 'quantity' => $locked->quantity, 'reason' => $reason,
            ], $locked->unit_id);

            return $locked;
        });
    }
}
