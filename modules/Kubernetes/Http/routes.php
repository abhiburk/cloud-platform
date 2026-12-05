<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Kubernetes\Http\Controllers\ClusterController;

// Mounted under /api/v1 with the API middleware (KubernetesServiceProvider). Clusters cost money to create or start:
// only while CloudBill says the account is ready.
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::get('/kubernetes/options', [ClusterController::class, 'options'])->name('api.v1.kubernetes.options');
    Route::post('/kubernetes/estimate', [ClusterController::class, 'estimate'])->middleware('throttle:60,1')->name('api.v1.kubernetes.estimate');
    Route::get('/kubernetes', [ClusterController::class, 'index'])->name('api.v1.kubernetes.index');
    Route::post('/kubernetes', [ClusterController::class, 'store'])->middleware(['billing.ready', 'throttle:10,1'])->name('api.v1.kubernetes.store');
    Route::prefix('/kubernetes/{cluster}')->whereUuid('cluster')->name('api.v1.kubernetes.')->group(function (): void {
        Route::get('/', [ClusterController::class, 'show'])->name('show');
        Route::delete('/', [ClusterController::class, 'destroy'])->middleware('throttle:20,1')->name('destroy');
        Route::post('/start', [ClusterController::class, 'act'])->defaults('action', 'start')->middleware(['billing.ready', 'throttle:20,1'])->name('start');
        Route::post('/stop', [ClusterController::class, 'act'])->defaults('action', 'stop')->middleware('throttle:20,1')->name('stop');
        Route::post('/scale', [ClusterController::class, 'scale'])->middleware(['billing.ready', 'throttle:20,1'])->name('scale');
        Route::post('/autoscaling', [ClusterController::class, 'autoscale'])->middleware(['billing.ready', 'throttle:20,1'])->name('autoscaling');
        Route::post('/upgrade', [ClusterController::class, 'upgrade'])->middleware('throttle:10,1')->name('upgrade');
        Route::get('/rules', [ClusterController::class, 'rules'])->name('rules');
        Route::post('/nodes/{node}/console', [ClusterController::class, 'console'])->whereUuid('node')->middleware('throttle:30,1')->name('nodes.console');
        Route::get('/kubeconfig', [ClusterController::class, 'kubeconfig'])->middleware('throttle:30,1')->name('kubeconfig');
    });
});
