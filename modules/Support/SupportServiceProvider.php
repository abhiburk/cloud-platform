<?php

declare(strict_types=1);

namespace Modules\Support;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Support: tickets between organizations and staff (docs/SUPPORT.md). */
final class SupportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\SupportTargetsCommand::class]);
        }

    }
}
