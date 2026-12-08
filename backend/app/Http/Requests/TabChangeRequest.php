<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Pedidos de alteração da comanda. A permissão de cada ação é conferida em ManageTab/TabAccess. */
final class TabChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $reason = ['required', 'string', 'min:3', 'max:200'];

        return ['version' => ['required', 'integer', 'min:1']] + match ($this->route()?->getName()) {
            'tabs.items.store' => [
                'id' => ['sometimes', 'nullable', 'uuid'],
                'service_id' => ['required_without:product_id', 'prohibits:product_id', 'nullable', 'uuid'],
                'product_id' => ['required_without:service_id', 'nullable', 'uuid'],
                'professional_id' => ['sometimes', 'nullable', 'uuid'],
                'quantity' => ['sometimes', 'integer', 'between:1,10'],
            ],
            'tabs.items.update' => ['professional_id' => ['required', 'uuid']],
            'tabs.items.adjust' => [
                'courtesy' => ['required', 'boolean'],
                'discount' => ['nullable', 'array'],
                'discount.type' => ['required_with:discount', Rule::in(['amount', 'percent'])],
                'discount.value' => ['required_with:discount', 'numeric', 'min:0', 'max:100000000'],
                'reason' => $reason,
            ],
            'tabs.adjust' => [
                'discount' => ['nullable', 'array'],
                'discount.type' => ['required_with:discount', Rule::in(['amount', 'percent'])],
                'discount.value' => ['required_with:discount', 'numeric', 'min:0', 'max:100000000'],
                'surcharge_cents' => ['required', 'integer', 'between:0,1000000'],
                'reason' => $reason,
            ],
            'tabs.cancel' => ['reason' => $reason],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reason' => 'motivo', 'discount.value' => 'desconto', 'surcharge_cents' => 'acréscimo', 'quantity' => 'quantidade'];
    }

    /** @return array{type: 'amount'|'percent', value: int|float}|null */
    public function discount(): ?array
    {
        /** @var array{type: 'amount'|'percent', value: int|float|string}|null $d */
        $d = $this->validated('discount');
        if ($d === null || (float) $d['value'] == 0.0) {
            return null;
        }

        return ['type' => $d['type'], 'value' => $d['type'] === 'amount' ? (int) $d['value'] : (float) $d['value']];
    }
}
