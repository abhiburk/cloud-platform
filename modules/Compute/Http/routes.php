<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Compute\Http\Controllers\MachineController;
use Modules\Compute\Http\Controllers\SshKeyController;

// Mounted under /api/v1 with the API middleware (ComputeServiceProvider).
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::get('/machines', [MachineController::class, 'index'])->name('api.v1.machines.index');
    // Creating or starting a machine makes it cost money: only while CloudBill says the account is ready.
    Route::post('/machines', [MachineController::class, 'store'])->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.machines.store');
    Route::post('/machines/estimate', [MachineController::class, 'estimate'])->middleware('throttle:60,1')->name('api.v1.machines.estimate');
    Route::get('/machines/{machine}', [MachineController::class, 'show'])->whereUuid('machine')->name('api.v1.machines.show');
    Route::post('/machines/{machine}/start', [MachineController::class, 'act'])->whereUuid('machine')->defaults('action', 'start')
        ->middleware(['billing.ready', 'throttle:30,1'])->name('api.v1.machines.start');
    Route::post('/machines/{machine}/stop', [MachineController::class, 'act'])->whereUuid('machine')->defaults('action', 'stop')
        ->middleware('throttle:30,1')->name('api.v1.machines.stop');
    Route::post('/machines/{machine}/reboot', [MachineController::class, 'act'])->whereUuid('machine')->defaults('action', 'reboot')
        ->middleware('throttle:30,1')->name('api.v1.machines.reboot');
    Route::post('/machines/{machine}/billing', [MachineController::class, 'billing'])->whereUuid('machine')->middleware(['billing.ready', 'throttle:10,1'])->name('api.v1.machines.billing');
    Route::delete('/machines/{machine}', [MachineController::class, 'destroy'])->whereUuid('machine')->middleware('throttle:30,1')->name('api.v1.machines.destroy');

    Route::get('/ssh-keys', [SshKeyController::class, 'index'])->name('api.v1.ssh-keys.index');
    Route::post('/ssh-keys', [SshKeyController::class, 'store'])->middleware('throttle:30,1')->name('api.v1.ssh-keys.store');
    Route::delete('/ssh-keys/{key}', [SshKeyController::class, 'destroy'])->whereUuid('key')->name('api.v1.ssh-keys.destroy');
});
