<?php

declare(strict_types=1);

namespace App\Filament\Resources\Quotas\Pages;

use App\Filament\Resources\Quotas\QuotaRequestResource;
use Filament\Resources\Pages\ManageRecords;

class ManageQuotaRequests extends ManageRecords
{
    protected static string $resource = QuotaRequestResource::class;
}
