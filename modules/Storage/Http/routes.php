<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Storage\Http\Controllers\SnapshotController;
use Modules\Storage\Http\Controllers\VolumeController;

// Mounted under /api/v1 with the API middleware (StorageServiceProvider); Laravel resource routes, actions as POST.
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::delete('/snapshots/{snapshot}', [SnapshotController::class, 'destroy'])->whereUuid('snapshot')->middleware('throttle:30,1')->name('api.v1.snapshots.destroy');
    Route::post('/snapshots/{snapshot}/revert', [SnapshotController::class, 'revert'])->whereUuid('snapshot')->middleware('throttle:30,1')->name('api.v1.snapshots.revert');
    Route::post('/volumes/estimate', [VolumeController::class, 'estimate'])->middleware('throttle:60,1')->name('api.v1.volumes.estimate');
    // Creating a volume makes it cost money: only while CloudBill says the account is ready.
    Route::apiResource('volumes', VolumeController::class)->only(['index', 'store', 'show', 'destroy'])
        ->names('api.v1.volumes')->middlewareFor('store', ['billing.ready', 'throttle:20,1'])->middlewareFor('destroy', 'throttle:30,1')
        ->where(['volume' => '[0-9a-f-]{36}']);
    Route::prefix('/volumes/{volume}')->whereUuid('volume')->name('api.v1.volumes.')->middleware('throttle:30,1')->group(function (): void {
        Route::post('/attach', [VolumeController::class, 'attach'])->name('attach');
        Route::post('/detach', [VolumeController::class, 'detach'])->name('detach');
        Route::post('/resize', [VolumeController::class, 'resize'])->middleware('billing.ready')->name('resize');
        Route::post('/billing', [VolumeController::class, 'billing'])->middleware('billing.ready')->name('billing');
        Route::post('/move', [VolumeController::class, 'move'])->name('move');
        // Snapshots: billed per GB-hour, so taking one needs a ready billing account.
        Route::get('/snapshots', [SnapshotController::class, 'index'])->name('snapshots.index');
        Route::post('/snapshots', [SnapshotController::class, 'store'])->middleware('billing.ready')->name('snapshots.store');
        Route::delete('/billing-switch', [VolumeController::class, 'cancelBillingSwitch'])->name('billing-switch');
    });
});
