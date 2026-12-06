<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* platform:preflight (docs/DEPLOYMENT.md): refuses an unsafe configuration before traffic is switched. */

it('refuses to run outside production unless asked', function (): void {
    $this->artisan('platform:preflight')->assertFailed()->expectsOutputToContain('not production');
});

it('checks configuration, CloudBill and the clouds, and fails on what is unsafe', function (): void {
    config(['app.debug' => true, 'session.secure' => true, 'app.url' => 'https://portal.example.com', 'cloudbill.url' => 'https://billing.example.com',
        'cloudbill.key' => 'cbk_test', 'cloudbill.webhook_secret' => 'whsec']);
    Http::fake(['*/me*' => Http::response(['data' => ['object' => 'integration']])]);
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    Region::query()->update(['is_enabled' => true]);   // regions on the simulated cloud, offered

    $this->artisan('platform:preflight', ['--allow-non-production' => true])->assertFailed()
        ->expectsOutputToContain('Set APP_DEBUG=false')
        ->expectsOutputToContain("Mail goes to 'array'")
        ->expectsOutputToContain('Turn these regions off (they run on the simulated cloud)')
        ->doesntExpectOutputToContain('Set SESSION_SECURE_COOKIE')
        ->doesntExpectOutputToContain('Set CLOUDBILL_WEBHOOK_SECRET');
});

it('runs the end-to-end journey only in development', function (): void {
    $this->artisan('platform:e2e')->assertFailed()->expectsOutputToContain('Development only');
});
