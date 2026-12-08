<?php

use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BrandingController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\PreferencesController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\ResolveOrganization;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:sensitive');
        Route::get('me', MeController::class);
        Route::patch('me/preferences', [PreferencesController::class, 'update']);

        Route::prefix('organizations/{organization}')
            ->whereUuid('organization')
            ->middleware([EnsurePasswordChanged::class, ResolveOrganization::class])
            ->group(function () {
                Route::get('home', HomeController::class);

                Route::get('branding', [BrandingController::class, 'show']);
                Route::patch('branding', [BrandingController::class, 'update']);
                Route::post('branding/preview', [BrandingController::class, 'preview']);
                Route::get('branding/logo', [BrandingController::class, 'logo']);
                Route::post('branding/logo', [BrandingController::class, 'storeLogo'])->middleware('throttle:sensitive');
                Route::delete('branding/logo', [BrandingController::class, 'destroyLogo']);

                Route::get('units', [UnitController::class, 'index']);
                Route::post('units', [UnitController::class, 'store']);
                Route::get('units/{unit}', [UnitController::class, 'show'])->whereUuid('unit');
                Route::patch('units/{unit}', [UnitController::class, 'update'])->whereUuid('unit');

                Route::get('roles', [RoleController::class, 'index']);

                Route::get('members', [MemberController::class, 'index']);
                Route::post('members', [MemberController::class, 'store']);
                Route::get('members/{member}', [MemberController::class, 'show'])->whereUuid('member');
                Route::patch('members/{member}', [MemberController::class, 'update'])->whereUuid('member');

                Route::get('audit-logs', [AuditLogController::class, 'index']);
            });
    });
});
