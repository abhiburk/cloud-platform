<?php

declare(strict_types=1);

namespace Modules\Network;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Network\Application\NetworkQuotas;
use Modules\Network\Console\SyncNetworksCommand;
use Modules\Quotas\Application\QuotaRegistry;

/** Network: isolated guest networks (CloudStack). Talks to the cloud through Infrastructure and to CloudBill through Billing. */
final class NetworkServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        NetworkQuotas::register($this->app->make(QuotaRegistry::class));
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([SyncNetworksCommand::class]);
        }
    }
}
