<?php

declare(strict_types=1);

namespace Modules\Organizations;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Organizations\Application\ActivityLog;

/** Organizations: customer accounts, their members and roles, and invitations. */
final class OrganizationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');
        ActivityLog::register();   // Organization → Activity: what people do
    }
}
