<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Marketplace\Http\Controllers\MarketplaceController;

// Mounted under /api/v1 with the API middleware (MarketplaceServiceProvider).

Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}/marketplace')->whereUuid('organization')->group(function (): void {
    Route::get('/apps', [MarketplaceController::class, 'index'])->name('api.v1.marketplace.apps.index');
    Route::get('/apps/{app}', [MarketplaceController::class, 'show'])->where('app', '[a-z0-9-]{1,60}')->name('api.v1.marketplace.apps.show');
});
