<?php

declare(strict_types=1);

namespace Modules\Billing;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Modules\Billing\CloudBill\CloudBillClient;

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
    }
}
