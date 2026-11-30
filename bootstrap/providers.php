<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FortifyServiceProvider;
use Modules\Billing\BillingServiceProvider;
use Modules\Infrastructure\InfrastructureServiceProvider;
use Modules\Organizations\OrganizationsServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    FortifyServiceProvider::class,
    BillingServiceProvider::class,
    InfrastructureServiceProvider::class,
    OrganizationsServiceProvider::class,
];
