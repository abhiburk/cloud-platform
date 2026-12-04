<?php

declare(strict_types=1);

namespace Modules\Infrastructure;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Listeners\DeleteCloudProjects;
use Modules\Infrastructure\Listeners\RenameCloudProjects;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Organizations\Events\ProjectDeleting;
use Modules\Organizations\Events\ProjectRenamed;

/** Infrastructure: the only module that talks to the cloud. The provider is configuration (`infrastructure.provider`). */
final class InfrastructureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SimulatedCloudStack::class, static fn (Application $app): SimulatedCloudStack => new SimulatedCloudStack(
            $app->make('db')->connection(), $app->make('cache')->store(), config()->integer('infrastructure.simulated.job_seconds'),
        ));
        $this->app->scoped(Connections::class);
        // The configured cloud, for what is not tied to a region yet (catalog sizes and network offerings until A5/A7).
        $this->app->bind(CloudProvider::class, static fn (Application $app): CloudProvider => match (config('infrastructure.provider')) {
            'simulated' => $app->make(SimulatedCloudStack::class),
            default => throw new \LogicException('Unknown infrastructure.provider '.var_export(config('infrastructure.provider'), true).'.'),
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Event::listen(ProjectRenamed::class, RenameCloudProjects::class);
        Event::listen(ProjectDeleting::class, DeleteCloudProjects::class);
    }
}
