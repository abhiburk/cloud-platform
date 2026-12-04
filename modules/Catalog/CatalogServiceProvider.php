<?php

declare(strict_types=1);

namespace Modules\Catalog;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Catalog\Console\PublishCatalogCommand;
use Modules\Catalog\Console\SyncCatalogCommand;

/** Catalog: regions, images and sizes customers choose from, synced from the cloud and priced by CloudBill. */
final class CatalogServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([SyncCatalogCommand::class, PublishCatalogCommand::class]);
        }
    }
}
