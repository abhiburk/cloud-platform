<?php

declare(strict_types=1);

namespace Modules\Kubernetes;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Kubernetes\Console\SyncKubernetesCommand;

/** Kubernetes clusters (docs/KUBERNETES.md): CloudStack Kubernetes Service clusters customers create and run. */
final class KubernetesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        if (is_file(__DIR__.'/Http/routes.php')) {
            Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([SyncKubernetesCommand::class]);
        }
    }
}
