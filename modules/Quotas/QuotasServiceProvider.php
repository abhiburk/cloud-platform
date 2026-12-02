<?php

declare(strict_types=1);

namespace Modules\Quotas;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Billing\Events\BillingReady;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Console\SendQuotaAlertsCommand;

/**
 * Quotas: app-level limits per resource, in layers (tier, staff override, region, project), independent of the cloud
 * provider. Modules register their resources with the QuotaRegistry and check orders through Quotas.
 */
final class QuotasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(QuotaRegistry::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        // Starter → Standard (or wherever the tier says) once CloudBill says the billing account is ready.
        Event::listen(BillingReady::class, fn (BillingReady $event) => $this->app->make(Quotas::class)->promote($event->organizationId));
        if ($this->app->runningInConsole()) {
            $this->commands([SendQuotaAlertsCommand::class]);
        }
    }
}
