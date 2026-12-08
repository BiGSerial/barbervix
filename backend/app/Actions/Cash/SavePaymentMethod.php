<?php

namespace App\Actions\Cash;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Models\PaymentMethod;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;

/** Cadastro das formas de pagamento da unidade (1.7). Dinheiro é único e não pode ser desativado. */
final class SavePaymentMethod
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{name?: string, kind?: string, active?: bool}  $data */
    public function __invoke(Unit $unit, ?PaymentMethod $method, array $data): PaymentMethod
    {
        return DB::transaction(function () use ($unit, $method, $data) {
            if (isset($data['name'])) {
                $data['name'] = trim($data['name']);
                $taken = PaymentMethod::query()->where('unit_id', $unit->id)->whereRaw('lower(name) = lower(?)', [$data['name']])
                    ->when($method, fn ($q) => $q->whereKeyNot($method->id))->exists();
                if ($taken) {
                    throw new BusinessRuleException('payment_method_taken', 'Já existe uma forma com esse nome nesta unidade.', 409, ['name' => ['Nome já usado.']]);
                }
            }
            if ($method === null) {
                if (($data['kind'] ?? null) === 'cash') {
                    throw new BusinessRuleException('cash_method_exists', 'A unidade já tem a forma Dinheiro.', 409, ['kind' => ['Dinheiro já existe.']]);
                }
                $method = PaymentMethod::create($data + ['unit_id' => $unit->id, 'position' => (int) PaymentMethod::query()->where('unit_id', $unit->id)->max('position') + 1]);
                $this->audit->record('payment_method.created', $method, null, $method->only(['name', 'kind']), $unit->id);

                return $method;
            }
            if ($method->kind === 'cash' && ($data['active'] ?? true) === false) {
                throw new BusinessRuleException('cash_method_required', 'Dinheiro não pode ser desativado: o caixa conta o troco por ela.', 409);
            }
            unset($data['kind']); // o tipo não muda depois de criado (relatórios por forma)
            $before = $method->getAttributes();
            $method->fill($data)->save();
            [$old, $new] = AuditLogger::diff($before, $method);
            if ($new !== []) {
                $this->audit->record('payment_method.updated', $method, $old, $new, $unit->id);
            }

            return $method;
        });
    }
}
