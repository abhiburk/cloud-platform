<?php

declare(strict_types=1);

namespace Modules\Kubernetes;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Kubernetes\Application\ClusterActionFinished;
use Modules\Kubernetes\Application\KubernetesQuotas;
use Modules\Kubernetes\Application\TellClusterOwner;
use Modules\Kubernetes\Console\SyncKubernetesCommand;
use Modules\Quotas\Application\QuotaRegistry;

/** Kubernetes clusters (docs/KUBERNETES.md): CloudStack Kubernetes Service clusters customers create and run. */
final class KubernetesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        KubernetesQuotas::register($this->app->make(QuotaRegistry::class));   // after Compute's (providers' order)
        Event::listen(ClusterActionFinished::class, TellClusterOwner::class);
        if (is_file(__DIR__.'/Http/routes.php')) {
            Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([SyncKubernetesCommand::class]);
        }
    }
}
