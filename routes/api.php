<?php

declare(strict_types=1);

use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\TasksController;
use Illuminate\Support\Facades\Route;

/*
| Portal API, mounted at /api/v1 (bootstrap/app.php). The single-page app authenticates with Sanctum's session
| cookie; sign-in, sign-up, verification, password reset and two-step sign-in are Fortify's routes under /auth.
*/

Route::get('/health', HealthController::class)->name('api.v1.health');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', MeController::class)->name('api.v1.me');
    // Ends a staff member's session as this customer (the banner's button); back to the admin.
    Route::post('/impersonation/end', [MeController::class, 'endImpersonation'])->name('api.v1.impersonation.end');
    Route::get('/organizations/{organization}/dashboard', DashboardController::class)->whereUuid('organization')->middleware('verified')->name('api.v1.dashboard');
    // Work in progress for the header's task indicator (polled; moves busy resources along).
    Route::get('/organizations/{organization}/tasks', TasksController::class)->whereUuid('organization')->middleware('verified')->name('api.v1.tasks');
    Route::patch('/me', [ProfileController::class, 'update'])->middleware('throttle:30,1')->name('api.v1.me.update');
    Route::post('/me/avatar', [ProfileController::class, 'storeAvatar'])->middleware('throttle:10,1')->name('api.v1.me.avatar.store');
    Route::delete('/me/avatar', [ProfileController::class, 'destroyAvatar'])->name('api.v1.me.avatar.destroy');
    Route::get('/me/deletion', [ProfileController::class, 'deletion'])->name('api.v1.me.deletion');
    Route::delete('/me', [ProfileController::class, 'destroy'])->middleware('throttle:5,1')->name('api.v1.me.destroy');
    Route::get('/me/sessions', [ProfileController::class, 'sessions'])->name('api.v1.me.sessions.index');
    Route::delete('/me/sessions/{session}', [ProfileController::class, 'destroySession'])->where('session', 'others|[0-9a-f]{64}')->middleware('throttle:20,1')->name('api.v1.me.sessions.destroy');
    Route::get('/me/passkeys', [ProfileController::class, 'passkeys'])->name('api.v1.me.passkeys.index');
});
