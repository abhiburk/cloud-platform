<?php

declare(strict_types=1);

namespace Modules\Storage;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Compute\Events\MachineDeployed;
use Modules\Compute\Events\MachineDestroyed;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Storage\Application\StorageQuotas;
use Modules\Storage\Console\SyncVolumesCommand;
use Modules\Storage\Listeners\CreateDisksOfDeployedMachine;
use Modules\Storage\Listeners\DetachFromDestroyedMachine;

/** Storage: data volumes. Talks to the cloud through Infrastructure and to CloudBill through Billing. */
final class StorageServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        StorageQuotas::register($this->app->make(QuotaRegistry::class));
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        Event::listen(MachineDestroyed::class, DetachFromDestroyedMachine::class);
        Event::listen(MachineDeployed::class, CreateDisksOfDeployedMachine::class);
        if ($this->app->runningInConsole()) {
            $this->commands([SyncVolumesCommand::class]);
        }
    }
}
