<?php

declare(strict_types=1);

namespace Modules\Organizations;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Organizations\Application\ActivityLog;

/** Organizations: customer accounts, their members and roles, and invitations. */
final class OrganizationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        ActivityLog::register();
        // Choosing a password from an emailed link proves the mailbox: the address counts as confirmed (StaffOnboarding).
        Event::listen(PasswordReset::class, static function (PasswordReset $event): void {
            if ($event->user instanceof MustVerifyEmail && ! $event->user->hasVerifiedEmail()) {
                $event->user->markEmailAsVerified();
            }
        });   // Organization → Activity: what people do
    }
}
