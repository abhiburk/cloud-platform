<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Site\Http\Controllers\SiteController;

// Mounted under /api/v1 with the API middleware (SiteServiceProvider).
Route::get('/site', [SiteController::class, 'show'])->name('api.v1.site');
Route::get('/status', [SiteController::class, 'status'])->middleware('throttle:120,1')->name('api.v1.status');   // the public status page
Route::get('/legal/{slug}', [SiteController::class, 'legal'])->where('slug', '[a-z-]+')->name('api.v1.legal.show');
Route::post('/legal/{document}/accept', [SiteController::class, 'accept'])->whereUuid('document')->middleware('auth:sanctum')->name('api.v1.legal.accept');
