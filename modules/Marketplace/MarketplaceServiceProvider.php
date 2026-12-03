<?php

declare(strict_types=1);

namespace Modules\Marketplace;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Marketplace: staff-made apps (an image plus a startup script) customers create machines from, and account services (docs/ADDONS.md). */
final class MarketplaceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\SyncServicesCommand::class]);
        }
    }
}
