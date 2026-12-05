<?php

declare(strict_types=1);

namespace Modules\Notifications;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Notifications\Console\SendAnnouncementsCommand;
use Modules\Notifications\Listeners\SecurityNotices;

/** Notifications: the inbox, per-organization settings, and security notices. Other modules send through `Notifier`. */
final class NotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        Event::subscribe(SecurityNotices::class);
        if ($this->app->runningInConsole()) {
            $this->commands([SendAnnouncementsCommand::class]);
        }
    }
}
