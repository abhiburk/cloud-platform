<?php

declare(strict_types=1);

namespace Modules\ObjectStorage;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\ObjectStorage\Application\BucketQuotas;
use Modules\ObjectStorage\Console\BillBucketsCommand;
use Modules\ObjectStorage\Console\SyncBucketsCommand;
use Modules\Quotas\Application\QuotaRegistry;

/** Object storage (docs/OBJECT_STORAGE.md): customers' S3-compatible buckets. */
final class ObjectStorageServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        BucketQuotas::register($this->app->make(QuotaRegistry::class));
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([SyncBucketsCommand::class, BillBucketsCommand::class]);
        }
    }
}
