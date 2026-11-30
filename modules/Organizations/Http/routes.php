<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Organizations\Http\Controllers\InvitationController;
use Modules\Organizations\Http\Controllers\MemberController;
use Modules\Organizations\Http\Controllers\OrganizationController;

// Mounted under /api/v1 with the API middleware (OrganizationsServiceProvider).

Route::get('/invitations/{token}', [InvitationController::class, 'preview'])->middleware('throttle:30,1')->name('api.v1.invitations.preview');

Route::middleware(['auth:sanctum', 'verified'])->group(function (): void {
    Route::post('/invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('throttle:10,1')->name('api.v1.invitations.accept');

    Route::get('/organizations', [OrganizationController::class, 'index'])->name('api.v1.organizations.index');
    Route::post('/organizations', [OrganizationController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.organizations.store');

    Route::prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
        Route::get('/', [OrganizationController::class, 'show'])->name('api.v1.organizations.show');
        Route::patch('/', [OrganizationController::class, 'update'])->name('api.v1.organizations.update');
        Route::post('/switch', [OrganizationController::class, 'switch'])->name('api.v1.organizations.switch');

        Route::get('/members', [MemberController::class, 'index'])->name('api.v1.members.index');
        Route::patch('/members/{member}', [MemberController::class, 'update'])->whereUuid('member')->name('api.v1.members.update');
        Route::delete('/members/{member}', [MemberController::class, 'destroy'])->whereUuid('member')->name('api.v1.members.destroy');
        Route::post('/transfer-ownership', [MemberController::class, 'transferOwnership'])->name('api.v1.organizations.transfer-ownership');

        Route::get('/invitations', [InvitationController::class, 'index'])->name('api.v1.invitations.index');
        Route::post('/invitations', [InvitationController::class, 'store'])->middleware('throttle:20,1')->name('api.v1.invitations.store');
        Route::post('/invitations/{invitation}/resend', [InvitationController::class, 'resend'])->whereUuid('invitation')->middleware('throttle:10,1')->name('api.v1.invitations.resend');
        Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->whereUuid('invitation')->name('api.v1.invitations.destroy');
    });
});
