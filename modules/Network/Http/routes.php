<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Network\Http\Controllers\NetworkController;
use Modules\Network\Http\Controllers\VpcController;

// Mounted under /api/v1 with the API middleware (NetworkServiceProvider); Laravel resource routes.
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::post('/networks/estimate', [NetworkController::class, 'estimate'])->middleware('throttle:60,1')->name('api.v1.networks.estimate');
    Route::apiResource('networks', NetworkController::class)->only(['index', 'store', 'show', 'destroy'])
        ->names('api.v1.networks')->middlewareFor('store', ['billing.ready', 'throttle:20,1'])->middlewareFor('destroy', 'throttle:30,1')
        ->where(['network' => '[0-9a-f-]{36}']);
    Route::prefix('/networks/{network}')->whereUuid('network')->name('api.v1.networks.')->middleware('throttle:30,1')->group(function (): void {
        Route::post('/billing', [NetworkController::class, 'billing'])->middleware('billing.ready')->name('billing');
        Route::post('/move', [NetworkController::class, 'move'])->name('move');
        Route::delete('/billing-switch', [NetworkController::class, 'cancelBillingSwitch'])->name('billing-switch');
    });
    // VPCs and their tiers (docs/NETWORKING.md, VPCs); a tier is deleted as a network.
    Route::apiResource('vpcs', VpcController::class)->only(['index', 'store', 'show', 'destroy'])
        ->names('api.v1.vpcs')->middlewareFor('store', ['billing.ready', 'throttle:20,1'])->middlewareFor('destroy', 'throttle:30,1')
        ->where(['vpc' => '[0-9a-f-]{36}']);
    Route::post('/vpcs/{vpc}/tiers', [VpcController::class, 'storeTier'])->whereUuid('vpc')->middleware(['billing.ready', 'throttle:30,1'])->name('api.v1.vpcs.tiers.store');
});
