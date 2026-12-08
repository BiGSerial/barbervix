<?php

namespace App\Http\Requests;

use App\Domain\Agenda\ServiceSelection;
use Illuminate\Foundation\Http\FormRequest;

/** Criar (POST /appointments) ou remarcar (POST /appointments/{id}/reschedule). */
final class AppointmentRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->routeIs('appointments.store');

        return [
            'id' => ['sometimes', 'uuid'],
            'unit_id' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'client_id' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'service_ids' => [$creating ? 'required' : 'prohibited', 'array', 'min:1', 'max:'.ServiceSelection::MAX_ITEMS],
            'service_ids.*' => ['uuid'],
            'professional_id' => ['nullable', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'note' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:200'],
        ];
    }
}
