<?php

declare(strict_types=1);

namespace Modules\Network;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Network\Console\SyncNetworksCommand;

/** Network: isolated guest networks (CloudStack). Talks to the cloud through Infrastructure and to CloudBill through Billing. */
final class NetworkServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([SyncNetworksCommand::class]);
        }
    }
}
