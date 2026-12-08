<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Home\BuildHome;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HomeController extends Controller
{
    public function __invoke(Request $request, BuildHome $build): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $build($user)]);
    }
}
