<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Conferência de uma forma no fechamento do caixa. Acessada só pelo caixa.
 *
 * @property string $id
 * @property string $cash_session_id
 * @property string $payment_method_id
 * @property string $method_name
 * @property string $method_kind
 * @property int $expected_cents
 * @property int $informed_cents
 * @property int $difference_cents
 * @property string|null $justification
 */
class CashSessionCount extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expected_cents' => 'integer', 'informed_cents' => 'integer', 'difference_cents' => 'integer'];
    }
}
