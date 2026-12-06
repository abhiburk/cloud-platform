<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FortifyServiceProvider;
use Modules\Billing\BillingServiceProvider;
use Modules\Catalog\CatalogServiceProvider;
use Modules\Compute\ComputeServiceProvider;
use Modules\Infrastructure\InfrastructureServiceProvider;
use Modules\Kubernetes\KubernetesServiceProvider;
use Modules\Marketplace\MarketplaceServiceProvider;
use Modules\Network\NetworkServiceProvider;
use Modules\Notifications\NotificationsServiceProvider;
use Modules\ObjectStorage\ObjectStorageServiceProvider;
use Modules\Organizations\OrganizationsServiceProvider;
use Modules\Quotas\QuotasServiceProvider;
use Modules\Site\SiteServiceProvider;
use Modules\Storage\StorageServiceProvider;
use Modules\Support\SupportServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    FortifyServiceProvider::class,
    BillingServiceProvider::class,
    InfrastructureServiceProvider::class,
    OrganizationsServiceProvider::class,
    SiteServiceProvider::class,
    CatalogServiceProvider::class,
    QuotasServiceProvider::class,
    MarketplaceServiceProvider::class,
    ComputeServiceProvider::class,
    KubernetesServiceProvider::class,
    ObjectStorageServiceProvider::class,
    StorageServiceProvider::class,
    NetworkServiceProvider::class,
    NotificationsServiceProvider::class,
    SupportServiceProvider::class,
];
