<?php

declare(strict_types=1);

namespace Modules\Compute;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Billing\Contracts\MachinePower;
use Modules\Compute\Application\ComputeQuotas;
use Modules\Compute\Application\EnforcedPower;
use Modules\Compute\Console\MeterBandwidthCommand;
use Modules\Compute\Console\RunBillingSwitchesCommand;
use Modules\Compute\Console\SampleMachineMetricsCommand;
use Modules\Compute\Console\SyncAutoscaleGroupsCommand;
use Modules\Compute\Console\SyncMachinesCommand;
use Modules\Compute\Listeners\RecordPublicIp;
use Modules\Network\Events\PublicIpReady;
use Modules\Quotas\Application\QuotaRegistry;

/** Compute: machines and SSH keys. Talks to the cloud through Infrastructure and to CloudBill through Billing. */
final class ComputeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MachinePower::class, EnforcedPower::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        ComputeQuotas::register($this->app->make(QuotaRegistry::class));
        Event::listen(PublicIpReady::class, RecordPublicIp::class);
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([SyncAutoscaleGroupsCommand::class, SyncMachinesCommand::class, SampleMachineMetricsCommand::class, RunBillingSwitchesCommand::class, MeterBandwidthCommand::class]);
        }
    }
}
