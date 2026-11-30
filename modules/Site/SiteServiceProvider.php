<?php

declare(strict_types=1);

namespace Modules\Site;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Site\Application\SiteInfo;
use Modules\Site\Domain\Brand;
use Modules\Site\Domain\LegalDocument;

/** Site: branding and legal documents, shown by the portal and edited in the admin panel. */
final class SiteServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/Http/routes.php');

        // Any branding or legal change shows at once.
        foreach ([Brand::class, LegalDocument::class] as $model) {
            $model::saved(static fn () => SiteInfo::forget());
            $model::deleted(static fn () => SiteInfo::forget());
        }
    }
}
