<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Marketplace\Http\Controllers\MarketplaceController;
use Modules\Marketplace\Http\Controllers\ServiceController;

// Mounted under /api/v1 with the API middleware (MarketplaceServiceProvider).

Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}/marketplace')->whereUuid('organization')->group(function (): void {
    Route::get('/apps', [MarketplaceController::class, 'index'])->name('api.v1.marketplace.apps.index');
    Route::get('/apps/{app}', [MarketplaceController::class, 'show'])->where('app', '[a-z0-9-]{1,60}')->name('api.v1.marketplace.apps.show');
    // Account services (docs/ADDONS.md §2).
    Route::get('/services', [ServiceController::class, 'index'])->name('api.v1.marketplace.services.index');
    Route::post('/services', [ServiceController::class, 'store'])->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.marketplace.services.store');
    Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->whereUuid('service')->middleware('throttle:20,1')->name('api.v1.marketplace.services.destroy');
});
