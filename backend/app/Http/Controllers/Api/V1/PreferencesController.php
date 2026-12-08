<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Users\UpdatePreferences;
use App\Http\Controllers\Controller;
use App\Http\Requests\PreferencesRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;

final class PreferencesController extends Controller
{
    public function update(PreferencesRequest $request, UpdatePreferences $update): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $update($user, $request->validated())]);
    }
}
