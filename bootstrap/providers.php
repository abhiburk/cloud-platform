<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use Modules\Billing\BillingServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    BillingServiceProvider::class,
];
