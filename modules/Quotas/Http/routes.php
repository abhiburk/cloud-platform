<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Quotas\Http\Controllers\QuotaController;

// Mounted under /api/v1 with the API middleware (QuotasServiceProvider).

Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::get('/quotas', [QuotaController::class, 'show'])->name('api.v1.quotas.show');
    Route::get('/projects/{project}/quotas', [QuotaController::class, 'project'])->whereUuid('project')->name('api.v1.quotas.project');
    Route::put('/projects/{project}/quotas', [QuotaController::class, 'updateProject'])->whereUuid('project')->middleware('throttle:30,1')->name('api.v1.quotas.project.update');
    Route::post('/quota-requests', [QuotaController::class, 'storeRequest'])->middleware('throttle:10,1')->name('api.v1.quota-requests.store');
    Route::delete('/quota-requests/{quotaRequest}', [QuotaController::class, 'withdrawRequest'])->whereUuid('quotaRequest')->name('api.v1.quota-requests.withdraw');
});
