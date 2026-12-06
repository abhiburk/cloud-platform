<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\ObjectStorage\Http\Controllers\BucketController;

// Mounted under /api/v1 with the API middleware (ObjectStorageServiceProvider).
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::get('/buckets/options', [BucketController::class, 'options'])->name('api.v1.buckets.options');
    Route::get('/buckets', [BucketController::class, 'index'])->name('api.v1.buckets.index');
    Route::post('/buckets', [BucketController::class, 'store'])->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.buckets.store');
    Route::prefix('/buckets/{bucket}')->whereUuid('bucket')->name('api.v1.buckets.')->group(function (): void {
        Route::get('/', [BucketController::class, 'show'])->name('show');
        Route::put('/', [BucketController::class, 'update'])->middleware('throttle:30,1')->name('update');
        Route::delete('/', [BucketController::class, 'destroy'])->middleware('throttle:30,1')->name('destroy');
        Route::post('/credentials', [BucketController::class, 'credentials'])->middleware('throttle:30,1')->name('credentials');
    });
});
