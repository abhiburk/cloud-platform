<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Catalog\Http\Controllers\CatalogController;
use Modules\Catalog\Http\Controllers\PrivateImageController;

// Mounted under /api/v1 with the API middleware (CatalogServiceProvider).
Route::middleware(['auth:sanctum', 'verified'])->get('/organizations/{organization}/catalog', [CatalogController::class, 'show'])
    ->whereUuid('organization')->name('api.v1.catalog.show');

// An organization's own templates and ISOs (docs/IMAGES.md).
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::get('/images', [PrivateImageController::class, 'index'])->name('api.v1.images.index');
    Route::get('/os-types', [PrivateImageController::class, 'osTypes'])->middleware('throttle:60,1')->name('api.v1.os-types.index');
    Route::post('/images', [PrivateImageController::class, 'store'])->middleware('throttle:20,1')->name('api.v1.images.store');
    Route::patch('/images/{image}', [PrivateImageController::class, 'update'])->whereUuid('image')->middleware('throttle:30,1')->name('api.v1.images.update');
    Route::delete('/images/{image}', [PrivateImageController::class, 'destroy'])->whereUuid('image')->middleware('throttle:30,1')->name('api.v1.images.destroy');
});
