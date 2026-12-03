<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Support\Http\Controllers\HelpController;
use Modules\Support\Http\Controllers\TicketController;

// Mounted under /api/v1 with the API middleware (SupportServiceProvider).

Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}/support')->whereUuid('organization')->group(function (): void {
    Route::get('/tickets', [TicketController::class, 'index'])->name('api.v1.support.tickets.index');
    Route::post('/tickets', [TicketController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.support.tickets.store');
    Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->whereUuid('ticket')->name('api.v1.support.tickets.show');
    Route::post('/tickets/{ticket}/replies', [TicketController::class, 'reply'])->whereUuid('ticket')->middleware('throttle:30,1')->name('api.v1.support.tickets.replies.store');
    Route::post('/tickets/{ticket}/resolve', [TicketController::class, 'resolve'])->whereUuid('ticket')->middleware('throttle:30,1')->name('api.v1.support.tickets.resolve');
    Route::get('/attachments/{attachment}', [TicketController::class, 'attachment'])->whereUuid('attachment')->middleware('throttle:60,1')->name('api.v1.support.attachments.show');
});

// Help guides (docs/SUPPORT.md §4): for anyone signed in.
Route::middleware(['auth:sanctum', 'verified', 'throttle:120,1'])->prefix('/help')->group(function (): void {
    Route::get('/topics', [HelpController::class, 'topics'])->name('api.v1.help.topics');
    Route::get('/articles', [HelpController::class, 'articles'])->name('api.v1.help.articles.index');
    Route::get('/articles/{slug}', [HelpController::class, 'article'])->where('slug', '[a-z0-9-]{1,120}')->name('api.v1.help.articles.show');
});
