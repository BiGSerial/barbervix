<?php

namespace App\Http\Requests;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

/** Semana de horários: funcionamento da unidade (intervals) ou expediente (work + breaks). */
final class WeekRequest extends FormRequest
{
    private const TIME = 'regex:/^([01]\d|2[0-4]):[0-5]\d$/';

    public function authorize(): bool
    {
        return app(TenantContext::class)->can(Permission::SchedulesManage);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'days' => ['present', 'array', 'max:7'],
            'days.*.weekday' => ['required', 'integer', 'between:0,6', 'distinct'],
        ];
        foreach (['intervals', 'work', 'breaks'] as $key) {
            $rules["days.*.{$key}"] = ['sometimes', 'array', 'max:6'];
            $rules["days.*.{$key}.*.start"] = ['required', 'string', self::TIME];
            $rules["days.*.{$key}.*.end"] = ['required', 'string', self::TIME];
        }
        if ($this->routeIs('*.schedule.update')) {
            $rules['unit_id'] = ['required', 'uuid'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['regex' => 'Use o formato HH:MM.'];
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    public function days(array $keys): array
    {
        /** @var list<array<string, mixed>> $days */
        $days = $this->validated('days');

        return array_map(function (array $d) use ($keys) {
            $out = ['weekday' => (int) $d['weekday']];
            foreach ($keys as $k) {
                $out[$k] = array_values($d[$k] ?? []);
            }

            return $out;
        }, $days);
    }
}
