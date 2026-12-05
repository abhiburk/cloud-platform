<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\AnnouncementController;
use Modules\Notifications\Http\Controllers\InboxController;
use Modules\Notifications\Http\Controllers\NotificationPreferenceController;

// Mounted under /api/v1 with the API middleware (NotificationsServiceProvider).
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me/notifications', [InboxController::class, 'index'])->name('api.v1.me.notifications.index');
    Route::get('/me/notifications/unread-count', [InboxController::class, 'unreadCount'])->middleware('throttle:120,1')->name('api.v1.me.notifications.unread-count');
    Route::post('/me/notifications/read-all', [InboxController::class, 'readAll'])->middleware('throttle:30,1')->name('api.v1.me.notifications.read-all');
    Route::post('/me/notifications/{notification}/read', [InboxController::class, 'read'])->whereUuid('notification')->middleware('throttle:120,1')->name('api.v1.me.notifications.read');

    Route::middleware('verified')->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
        Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show'])->name('api.v1.notification-preferences.show');
        Route::put('/notification-preferences', [NotificationPreferenceController::class, 'update'])->middleware('throttle:30,1')->name('api.v1.notification-preferences.update');
        Route::get('/announcements', [AnnouncementController::class, 'index'])->middleware('throttle:120,1')->name('api.v1.announcements.index');
    });
});
