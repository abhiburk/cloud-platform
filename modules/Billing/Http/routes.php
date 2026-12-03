<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Billing\Http\Controllers\BillingContactController;
use Modules\Billing\Http\Controllers\BudgetController;
use Modules\Billing\Http\Controllers\CloudBillWebhookController;
use Modules\Billing\Http\Controllers\InvoiceController;
use Modules\Billing\Http\Controllers\OfferController;
use Modules\Billing\Http\Controllers\OnboardingController;
use Modules\Billing\Http\Controllers\OrganizationClosureController;
use Modules\Billing\Http\Controllers\PaymentController;
use Modules\Billing\Http\Controllers\PaymentMethodController;
use Modules\Billing\Http\Controllers\SubscriptionController;

// Mounted under /api/v1 with the API middleware (BillingServiceProvider).

Route::post('/webhooks/cloudbill', CloudBillWebhookController::class)->name('api.v1.webhooks.cloudbill');

Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}/billing')->whereUuid('organization')->group(function (): void {
    Route::get('/requirements', [OnboardingController::class, 'requirements'])->name('api.v1.billing.requirements');
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('api.v1.billing.onboarding');
    Route::get('/account-status', [OnboardingController::class, 'accountStatus'])->name('api.v1.billing.account-status');
    Route::post('/setup', [OnboardingController::class, 'setUp'])->middleware('throttle:10,1')->name('api.v1.billing.setup');
    Route::get('/balance', [OnboardingController::class, 'balance'])->name('api.v1.billing.balance');
    Route::put('/low-balance-alert', [OnboardingController::class, 'lowBalanceAlert'])->middleware('throttle:10,1')->name('api.v1.billing.low-balance-alert');
    Route::get('/overview', [InvoiceController::class, 'overview'])->name('api.v1.billing.overview');
    Route::get('/spend', [InvoiceController::class, 'spend'])->name('api.v1.billing.spend');
    Route::get('/terms', [InvoiceController::class, 'terms'])->name('api.v1.billing.terms');
    Route::get('/costs', [InvoiceController::class, 'costs'])->middleware('throttle:30,1')->name('api.v1.billing.costs');
    Route::get('/budget', [BudgetController::class, 'show'])->name('api.v1.billing.budget.show');
    // Discounts and promotional credits (CloudBill's), and redeeming a coupon code.
    Route::get('/offers', [OfferController::class, 'index'])->name('api.v1.billing.offers.index');
    Route::post('/coupons', [OfferController::class, 'redeem'])->middleware('throttle:10,1')->name('api.v1.billing.coupons.redeem');
    Route::put('/budget', [BudgetController::class, 'update'])->middleware('throttle:10,1')->name('api.v1.billing.budget.update');
    Route::get('/details', [OnboardingController::class, 'details'])->name('api.v1.billing.details');
    Route::patch('/details', [OnboardingController::class, 'updateDetails'])->middleware('throttle:10,1')->name('api.v1.billing.details.update');
    Route::post('/verification', [OnboardingController::class, 'verify'])->middleware('throttle:5,1')->name('api.v1.billing.verification');
    Route::post('/top-up-link', [OnboardingController::class, 'topUpLink'])->middleware('throttle:10,1')->name('api.v1.billing.top-up-link');
    Route::post('/payment-method-link', [OnboardingController::class, 'paymentMethodLink'])->middleware('throttle:10,1')->name('api.v1.billing.payment-method-link');
    Route::post('/simulate-payment', [OnboardingController::class, 'simulate'])->middleware('throttle:20,1')->name('api.v1.billing.simulate-payment');
    Route::post('/payment-model', [OnboardingController::class, 'paymentModel'])->middleware('throttle:10,1')->name('api.v1.billing.payment-model');
});

// Invoices (Laravel resource routes): list, show, and actions on one invoice.
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::apiResource('subscriptions', SubscriptionController::class)->only(['index'])->names('api.v1.subscriptions');
    Route::apiResource('invoices', InvoiceController::class)->only(['index', 'show'])->names('api.v1.invoices')->where(['invoice' => '[0-9a-f-]{36}']);
    Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->whereUuid('invoice')->middleware('throttle:30,1')->name('api.v1.invoices.pdf');
    Route::apiResource('payment-methods', PaymentMethodController::class)->only(['index', 'store', 'destroy'])->names('api.v1.payment-methods')
        ->middlewareFor(['store', 'destroy'], 'throttle:10,1')->where(['payment_method' => '[0-9a-f-]{36}']);
    Route::post('/payment-methods/{payment_method}/make-default', [PaymentMethodController::class, 'makeDefault'])->whereUuid('payment_method')
        ->middleware('throttle:10,1')->name('api.v1.payment-methods.make-default');
    Route::get('/payments', [PaymentController::class, 'index'])->name('api.v1.payments.index');
    Route::get('/payments/summary', [PaymentController::class, 'summary'])->name('api.v1.payments.summary');
    Route::get('/closure', [OrganizationClosureController::class, 'show'])->name('api.v1.closure.show');
    Route::post('/closure', [OrganizationClosureController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.closure.store');
    Route::delete('/closure', [OrganizationClosureController::class, 'destroy'])->middleware('throttle:10,1')->name('api.v1.closure.destroy');
    Route::apiResource('billing-contacts', BillingContactController::class)->only(['index', 'store', 'update', 'destroy'])->names('api.v1.billing-contacts')
        ->where(['billing_contact' => '[0-9a-f-]{36}'])->middlewareFor(['store', 'update', 'destroy'], 'throttle:30,1');
    Route::get('/wallet-transactions', [PaymentController::class, 'walletTransactions'])->name('api.v1.wallet-transactions.index');
    Route::get('/wallet-transactions/{transaction}/breakdown', [PaymentController::class, 'walletTransactionBreakdown'])->whereUuid('transaction')->name('api.v1.wallet-transactions.breakdown');
    Route::get('/trial-credits', [PaymentController::class, 'trialCredits'])->name('api.v1.trial-credits.index');
    Route::post('/invoices/{invoice}/tax-withholdings', [InvoiceController::class, 'recordWithholding'])->whereUuid('invoice')->middleware('throttle:10,1')->name('api.v1.invoices.tax-withholdings.store');
    Route::post('/tax-withholdings/{tax_withholding}/certificate', [InvoiceController::class, 'withholdingCertificate'])->whereUuid('tax_withholding')->middleware('throttle:10,1')->name('api.v1.tax-withholdings.certificate');
    Route::get('/debit-notes', [InvoiceController::class, 'debitNotes'])->name('api.v1.debit-notes.index');
    Route::get('/debit-notes/{debitNote}/pdf', [InvoiceController::class, 'debitNotePdf'])->whereUuid('debitNote')->middleware('throttle:30,1')->name('api.v1.debit-notes.pdf');
    Route::post('/debit-notes/{debitNote}/payment-link', [InvoiceController::class, 'debitNotePaymentLink'])->whereUuid('debitNote')->middleware('throttle:10,1')->name('api.v1.debit-notes.payment-link');
    Route::post('/invoices/{invoice}/payment-link', [InvoiceController::class, 'paymentLink'])->whereUuid('invoice')->middleware('throttle:10,1')->name('api.v1.invoices.payment-link');
});
