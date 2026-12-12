<?php

namespace App\Models;

use App\Models\Concerns\OnCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Cobrança mensal de uma barbearia pela BarberVix (1.38, F). Registro manual; campos de gateway
 * preparados e vazios (F8).
 *
 * @property string $id
 * @property string $organization_id
 * @property Carbon $period
 * @property string $plan_name
 * @property int $amount_cents
 * @property Carbon $due_on
 * @property string $status
 * @property Carbon|null $paid_on
 * @property string|null $method
 * @property string|null $reference
 * @property string|null $void_reason
 * @property string|null $gateway
 * @property string|null $gateway_reference
 * @property string|null $payment_url
 * @property Carbon|null $created_at
 */
class Invoice extends Model
{
    use HasUuids, OnCentralConnection;

    public const OPEN = 'open';

    public const PAID = 'paid';

    public const VOID = 'void';

    public const METHODS = ['pix' => 'Pix', 'boleto' => 'Boleto', 'transferencia' => 'Transferência', 'cartao' => 'Cartão', 'dinheiro' => 'Dinheiro', 'outro' => 'Outro'];

    protected $fillable = ['organization_id', 'period', 'plan_name', 'amount_cents', 'due_on', 'status', 'paid_on', 'method', 'reference', 'void_reason'];

    protected function casts(): array
    {
        return ['period' => 'date', 'due_on' => 'date', 'paid_on' => 'date', 'amount_cents' => 'integer'];
    }
}
