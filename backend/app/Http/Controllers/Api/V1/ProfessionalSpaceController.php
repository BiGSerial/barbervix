<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Professionals\ProfessionalSpace;
use App\Actions\Schedules\OwnSchedule;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Meu dia e Meu perfil (1.36): sempre do próprio profissional, pelo vínculo do acesso. */
final class ProfessionalSpaceController extends Controller
{
    public function __construct(
        private readonly OwnSchedule $own,
        private readonly ProfessionalSpace $space,
    ) {}

    public function day(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['nullable', 'uuid']]);
        $professional = $this->own->professional();
        $unit = $this->own->unit($professional, $data['unit_id'] ?? null);

        return response()->json([
            'data' => $this->space->day($professional, $unit),
            'meta' => ['units' => $professional->units->where('status', 'active')->sortBy('name')->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()],
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->space->profile($this->own->professional(), $user)]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'headline' => ['sometimes', 'nullable', 'string', 'max:40'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:240'],
        ], [], ['headline' => 'frase de destaque', 'bio' => 'apresentação']);
        /** @var User $user */
        $user = $request->user();
        $professional = $this->own->professional();
        $this->space->saveAbout($professional, $data, $professional->units->first()?->id);

        return response()->json(['data' => $this->space->profile($professional->refresh(), $user)]);
    }
}
