<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\NetworkOfferingResource;
use App\Filament\Resources\Catalog\SyncFromCloud;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Resources\Pages\ManageRecords;

class ManageNetworkOfferings extends ManageRecords
{
    use DescribedList;

    protected static string $resource = NetworkOfferingResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncFromCloud::make()];
    }
}
