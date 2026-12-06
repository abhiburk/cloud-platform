<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Compute\Http\Controllers\AffinityGroupController;
use Modules\Compute\Http\Controllers\AutoscaleGroupController;
use Modules\Compute\Http\Controllers\BackupController;
use Modules\Compute\Http\Controllers\MachineAlertController;
use Modules\Compute\Http\Controllers\MachineController;
use Modules\Compute\Http\Controllers\MachineScheduleController;
use Modules\Compute\Http\Controllers\SshKeyController;

// Mounted under /api/v1 with the API middleware (ComputeServiceProvider). Resources follow Laravel's resource routes
// (plural path, {singular} parameter, api.v1.<resource>.index|store|show|update|destroy names); actions on one record
// are POST /<resource>/{record}/<action>.
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    // Autoscale groups (docs/MACHINE_AUTOSCALING.md).
    Route::get('/autoscale-groups/options', [AutoscaleGroupController::class, 'options'])->name('api.v1.autoscale-groups.options');
    Route::get('/autoscale-groups', [AutoscaleGroupController::class, 'index'])->name('api.v1.autoscale-groups.index');
    Route::post('/autoscale-groups', [AutoscaleGroupController::class, 'store'])->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.autoscale-groups.store');
    Route::prefix('/autoscale-groups/{group}')->whereUuid('group')->name('api.v1.autoscale-groups.')->group(function (): void {
        Route::get('/', [AutoscaleGroupController::class, 'show'])->name('show');
        Route::put('/', [AutoscaleGroupController::class, 'update'])->middleware(['billing.ready', 'throttle:30,1'])->name('update');
        Route::delete('/', [AutoscaleGroupController::class, 'destroy'])->middleware('throttle:30,1')->name('destroy');
        Route::post('/{action}', [AutoscaleGroupController::class, 'act'])->whereIn('action', ['pause', 'resume'])->middleware('throttle:30,1')->name('act');
        Route::post('/members/{member}/console', [AutoscaleGroupController::class, 'console'])->whereUuid('member')->middleware('throttle:30,1')->name('console');
    });
    // Creating or starting a machine makes it cost money: only while CloudBill says the account is ready.
    Route::post('/virtual-machines/estimate', [MachineController::class, 'estimate'])->middleware('throttle:60,1')->name('api.v1.virtual-machines.estimate');
    Route::apiResource('virtual-machines', MachineController::class)->only(['index', 'store', 'show', 'update', 'destroy'])
        ->names('api.v1.virtual-machines')->middlewareFor('store', ['billing.ready', 'throttle:20,1'])->middlewareFor('destroy', 'throttle:30,1')
        ->where(['virtual_machine' => '[0-9a-f-]{36}']);
    Route::prefix('/virtual-machines/{virtual_machine}')->whereUuid('virtual_machine')->name('api.v1.virtual-machines.')->group(function (): void {
        Route::post('/start', [MachineController::class, 'act'])->defaults('action', 'start')->middleware(['billing.ready', 'throttle:30,1'])->name('start');
        Route::post('/stop', [MachineController::class, 'act'])->defaults('action', 'stop')->middleware('throttle:30,1')->name('stop');
        Route::post('/reboot', [MachineController::class, 'act'])->defaults('action', 'reboot')->middleware('throttle:30,1')->name('reboot');
        Route::get('/settings', [MachineController::class, 'settings'])->name('settings.index');
        Route::put('/settings', [MachineController::class, 'updateSettings'])->middleware('throttle:20,1')->name('settings.update');
        Route::get('/alerts', [MachineAlertController::class, 'index'])->name('alerts.index');
        Route::post('/alerts', [MachineAlertController::class, 'store'])->middleware('throttle:30,1')->name('alerts.store');
        Route::put('/alerts/{alert}', [MachineAlertController::class, 'update'])->whereUuid('alert')->middleware('throttle:30,1')->name('alerts.update');
        Route::delete('/alerts/{alert}', [MachineAlertController::class, 'destroy'])->whereUuid('alert')->middleware('throttle:30,1')->name('alerts.destroy');
        Route::get('/schedules', [MachineScheduleController::class, 'index'])->name('schedules.index');
        Route::post('/schedules', [MachineScheduleController::class, 'store'])->middleware('throttle:30,1')->name('schedules.store');
        Route::put('/schedules/{schedule}', [MachineScheduleController::class, 'update'])->whereUuid('schedule')->middleware('throttle:30,1')->name('schedules.update');
        Route::delete('/schedules/{schedule}', [MachineScheduleController::class, 'destroy'])->whereUuid('schedule')->middleware('throttle:30,1')->name('schedules.destroy');
        Route::put('/security-groups', [MachineController::class, 'setSecurityGroups'])->middleware('throttle:20,1')->name('security-groups.update');
        Route::put('/affinity-groups', [MachineController::class, 'setAffinityGroups'])->middleware('throttle:20,1')->name('affinity-groups.update');
        Route::get('/nics', [MachineController::class, 'nics'])->name('nics.index');
        Route::post('/nics', [MachineController::class, 'addNic'])->middleware('throttle:20,1')->name('nics.store');
        Route::delete('/nics/{nic}', [MachineController::class, 'removeNic'])->middleware('throttle:20,1')->name('nics.destroy');
        Route::post('/nics/{nic}/default', [MachineController::class, 'defaultNic'])->middleware('throttle:20,1')->name('nics.default');
        Route::post('/reinstall', [MachineController::class, 'reinstall'])->middleware(['billing.ready', 'throttle:10,1'])->name('reinstall');
        Route::post('/ssh-key', [MachineController::class, 'resetSshKey'])->middleware('throttle:20,1')->name('ssh-key');
        Route::post('/console', [MachineController::class, 'console'])->middleware('throttle:30,1')->name('console');
        Route::post('/reset-password', [MachineController::class, 'resetPassword'])->middleware('throttle:30,1')->name('reset-password');
        Route::post('/billing', [MachineController::class, 'billing'])->middleware(['billing.ready', 'throttle:10,1'])->name('billing');
        Route::delete('/billing-switch', [MachineController::class, 'cancelBillingSwitch'])->middleware('throttle:10,1')->name('billing-switch.destroy');
        Route::post('/resize', [MachineController::class, 'resize'])->middleware(['billing.ready', 'throttle:10,1'])->name('resize');
        Route::get('/resize-preview', [MachineController::class, 'resizePreview'])->middleware('throttle:60,1')->name('resize-preview');
        Route::delete('/scheduled-resize', [MachineController::class, 'cancelScheduledResize'])->middleware('throttle:10,1')->name('scheduled-resize.destroy');
        Route::post('/addons', [MachineController::class, 'addAddon'])->middleware(['billing.ready', 'throttle:20,1'])->name('addons.store');
        Route::delete('/addons/{addon}', [MachineController::class, 'removeAddon'])->whereUuid('addon')->middleware('throttle:20,1')->name('addons.destroy');
        Route::get('/metrics', [MachineController::class, 'metrics'])->middleware('throttle:120,1')->name('metrics');
        Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
        Route::post('/backups', [BackupController::class, 'store'])->middleware(['billing.ready', 'throttle:10,1'])->name('backups.store');
        Route::post('/backup-plan', [BackupController::class, 'enable'])->middleware(['billing.ready', 'throttle:10,1'])->name('backup-plan.store');
        Route::delete('/backup-plan', [BackupController::class, 'disable'])->middleware('throttle:10,1')->name('backup-plan.destroy');
        Route::get('/isos', [MachineController::class, 'isos'])->name('isos.index');
        Route::post('/iso', [MachineController::class, 'attachIso'])->middleware('throttle:20,1')->name('iso.store');
        Route::delete('/iso', [MachineController::class, 'detachIso'])->middleware('throttle:20,1')->name('iso.destroy');
    });

    Route::get('/backups', [BackupController::class, 'all'])->name('api.v1.backups.all');
    Route::get('/backups/{backup}/disks', [BackupController::class, 'disks'])->whereUuid('backup')->name('api.v1.backups.disks');
    Route::post('/backups/{backup}/restore-volume', [BackupController::class, 'restoreVolume'])->whereUuid('backup')->middleware(['billing.ready', 'throttle:10,1'])->name('api.v1.backups.restore-volume');
    Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->whereUuid('backup')->middleware('throttle:10,1')->name('api.v1.backups.restore');
    Route::delete('/backups/{backup}', [BackupController::class, 'destroy'])->whereUuid('backup')->middleware('throttle:30,1')->name('api.v1.backups.destroy');

    Route::get('/affinity-groups', [AffinityGroupController::class, 'index'])->name('api.v1.affinity-groups.index');
    Route::post('/affinity-groups', [AffinityGroupController::class, 'store'])->middleware('throttle:20,1')->name('api.v1.affinity-groups.store');
    Route::delete('/affinity-groups/{affinity_group}', [AffinityGroupController::class, 'destroy'])->whereUuid('affinity_group')->middleware('throttle:20,1')->name('api.v1.affinity-groups.destroy');
    Route::apiResource('ssh-keys', SshKeyController::class)->only(['index', 'store', 'destroy'])
        ->names('api.v1.ssh-keys')->middlewareFor('store', 'throttle:30,1')->where(['ssh_key' => '[0-9a-f-]{36}']);
});
