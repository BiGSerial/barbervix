<?php

namespace App\Http\Requests;

use App\Models\TimeBlock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TimeBlockRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(TimeBlock::KINDS)],
            'unit_id' => ['nullable', 'uuid'],
            'professional_id' => ['nullable', 'uuid'],
            'station_id' => ['nullable', 'uuid'],
            'all_day' => ['required', 'boolean'],
            'start_date' => ['required_if:all_day,true', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['required_if:all_day,true', 'nullable', 'date_format:Y-m-d'],
            'starts_at' => ['required_if:all_day,false', 'nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['required_if:all_day,false', 'nullable', 'date_format:Y-m-d\TH:i'],
            // Sem dados de saúde: o texto de ajuda da tela orienta.
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }
}
