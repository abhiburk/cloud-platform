<?php

declare(strict_types=1);

namespace Modules\Billing;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Console\CloseOrganizationsCommand;
use Modules\Billing\Console\SendRenewalRemindersCommand;
use Modules\Billing\Console\SubscribeWebhooksCommand;
use Modules\Billing\Console\SyncEnforcementCommand;
use Modules\Billing\Console\TrialCreditsCommand;
use Modules\Billing\Http\Middleware\EnsureReadyForService;
use Modules\Billing\Kyc\KycProvider;
use Modules\Billing\Kyc\SimulatedKycProvider;

/** Billing: everything that touches CloudBill. Other modules use its application services, never the client directly. */
final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CloudBillClient::class, static fn ($app): CloudBillClient => new CloudBillClient(
            $app->make(HttpFactory::class),
            config()->string('cloudbill.url'),
            config('cloudbill.key'),
            config()->integer('cloudbill.timeout_seconds'),
            config()->integer('cloudbill.attempts'),
            config()->integer('cloudbill.max_retry_after_seconds'),
        ));
        // The simulated identity provider until a real one (Digio, IDfy, Signzy…) is chosen.
        $this->app->bind(KycProvider::class, SimulatedKycProvider::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        // The ready-for-service gate, for every route that creates a billable resource.
        Route::aliasMiddleware('billing.ready', EnsureReadyForService::class);
        if ($this->app->runningInConsole()) {
            $this->commands([CloseOrganizationsCommand::class, SendRenewalRemindersCommand::class, SubscribeWebhooksCommand::class, SyncEnforcementCommand::class, TrialCreditsCommand::class]);
        }
    }
}
