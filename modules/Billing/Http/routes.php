<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Billing\Http\Controllers\CloudBillWebhookController;
use Modules\Billing\Http\Controllers\OnboardingController;

// Mounted under /api/v1 with the API middleware (BillingServiceProvider).

Route::post('/webhooks/cloudbill', CloudBillWebhookController::class)->name('api.v1.webhooks.cloudbill');

Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}/billing')->whereUuid('organization')->group(function (): void {
    Route::get('/requirements', [OnboardingController::class, 'requirements'])->name('api.v1.billing.requirements');
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('api.v1.billing.onboarding');
    Route::post('/setup', [OnboardingController::class, 'setUp'])->middleware('throttle:10,1')->name('api.v1.billing.setup');
    Route::get('/balance', [OnboardingController::class, 'balance'])->name('api.v1.billing.balance');
    Route::get('/details', [OnboardingController::class, 'details'])->name('api.v1.billing.details');
    Route::patch('/details', [OnboardingController::class, 'updateDetails'])->middleware('throttle:10,1')->name('api.v1.billing.details.update');
    Route::post('/verification', [OnboardingController::class, 'verify'])->middleware('throttle:5,1')->name('api.v1.billing.verification');
    Route::post('/top-up-link', [OnboardingController::class, 'topUpLink'])->middleware('throttle:10,1')->name('api.v1.billing.top-up-link');
    Route::post('/payment-method-link', [OnboardingController::class, 'paymentMethodLink'])->middleware('throttle:10,1')->name('api.v1.billing.payment-method-link');
    Route::post('/simulate-payment', [OnboardingController::class, 'simulate'])->middleware('throttle:20,1')->name('api.v1.billing.simulate-payment');
    Route::post('/payment-model', [OnboardingController::class, 'paymentModel'])->middleware('throttle:10,1')->name('api.v1.billing.payment-model');
});
