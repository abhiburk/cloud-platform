<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Catalog\Http\Controllers\CatalogController;

// Mounted under /api/v1 with the API middleware (CatalogServiceProvider).
Route::middleware(['auth:sanctum', 'verified'])->get('/organizations/{organization}/catalog', [CatalogController::class, 'show'])
    ->whereUuid('organization')->name('api.v1.catalog.show');
