<?php

namespace App\Actions\Products;

use App\Actions\Finance\ManageBills;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Finance\FinanceCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\Bill;
use App\Models\Counterparty;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Receber mercadoria (1.34): várias entradas de estoque da mesma nota de compra, numa só operação.
 * Opcionalmente cria a conta a pagar da compra (categoria "Compra de estoque", fora do resultado, F9)
 * e já dá baixa quando foi paga na hora. Tudo ou nada: se um item falhar, nada é gravado.
 */
class ReceiveGoods
{
    public const MAX_ITEMS = 60;

    public function __construct(
        private readonly ManageStock $stock,
        private readonly ManageBills $bills,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  list<array{product_id: string, quantity: int, total_cost_cents: int|null}>  $items
     * @param  array{supplier_id: string|null, invoice_number: string|null, issued_on: string}  $invoice
     * @param  array{amount_cents: int, due_on: string, paid_now: bool, method: string|null}|null  $bill
     * @return array{entries: int, units: int, total_cents: int, bill: Bill|null}
     */
    public function handle(Unit $unit, array $items, array $invoice, ?array $bill, User $actor): array
    {
        if (! $this->context->can(Permission::StockManage) || ! $this->context->canAccessUnit($unit)) {
            throw new BusinessRuleException('forbidden', 'Receber mercadoria exige permissão para movimentar o estoque.', 403);
        }
        if ($bill !== null && ! $this->context->can(Permission::FinanceManage)) {
            throw new BusinessRuleException('forbidden', 'Lançar a conta da compra exige acesso ao financeiro.', 403);
        }
        if ($items === [] || count($items) > self::MAX_ITEMS) {
            throw new BusinessRuleException('items_invalid', 'Informe de 1 a '.self::MAX_ITEMS.' produtos.', 422, ['items' => ['Informe os produtos recebidos.']]);
        }
        $ids = array_column($items, 'product_id');
        if (count(array_unique($ids)) !== count($ids)) {
            throw new BusinessRuleException('items_duplicated', 'Cada produto aparece uma vez só. Some as quantidades na mesma linha.', 422, ['items' => ['Produto repetido.']]);
        }
        $products = Product::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($products->count() !== count($ids)) {
            throw new BusinessRuleException('product_not_found', 'Um dos produtos não foi encontrado.', 422, ['items' => ['Produto não encontrado.']]);
        }
        $supplier = $invoice['supplier_id'] === null ? null
            : (Counterparty::query()->whereKey($invoice['supplier_id'])->first() ?? throw new BusinessRuleException('supplier_not_found', 'Fornecedor não encontrado.', 422, ['supplier_id' => ['Fornecedor não encontrado.']]));
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
        if ($invoice['issued_on'] > $today) {
            throw new BusinessRuleException('issued_on_future', 'A data da nota não pode ser no futuro.', 422, ['issued_on' => ['Data no futuro.']]);
        }
        $seesCost = $this->context->can(Permission::ProductsManage);
        // Sem o nome do fornecedor (pode ser pessoa física): ele fica ligado à conta como contraparte.
        $note = $invoice['invoice_number'] !== null ? "Compra de mercadoria · nota {$invoice['invoice_number']}" : 'Compra de mercadoria';

        return DB::transaction(function () use ($unit, $items, $products, $bill, $actor, $supplier, $invoice, $seesCost, $note, $today) {
            $units = 0;
            $total = 0;
            foreach ($items as $item) {
                $cost = $seesCost ? $item['total_cost_cents'] : null;
                $package = $cost === null ? null : ['count' => 1, 'units' => $item['quantity'], 'cost_cents' => $cost, 'label' => null, 'remember' => false];
                $this->stock->entry($products[$item['product_id']], $unit, $item['quantity'], null, $note, $package);
                $units += $item['quantity'];
                $total += (int) $cost;
            }

            $created = null;
            if ($bill !== null) {
                $created = $this->bills->create($unit, [
                    'category' => FinanceCategory::Stock->value,
                    'description' => mb_substr($note, 0, 80),
                    'amount_cents' => $bill['amount_cents'],
                    'competence' => substr($invoice['issued_on'], 0, 7),
                    'due_on' => $bill['paid_now'] ? $today : $bill['due_on'],
                    'counterparty_id' => $supplier?->id,
                ], $actor);
                if ($bill['paid_now']) {
                    $created = $this->bills->pay($created, ['paid_on' => $today, 'method' => (string) $bill['method']], $actor);
                }
            }

            $this->audit->record('stock.goods_received', null, null, array_filter([
                'items' => count($items), 'units' => $units, 'invoice' => $invoice['invoice_number'],
                'total' => $seesCost ? Money::format($total) : null, 'bill' => $created?->id,
            ], fn ($v) => $v !== null), $unit->id);

            return ['entries' => count($items), 'units' => $units, 'total_cents' => $total, 'bill' => $created];
        });
    }
}
