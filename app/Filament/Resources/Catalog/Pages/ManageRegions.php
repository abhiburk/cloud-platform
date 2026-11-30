<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\RegionResource;
use App\Filament\Resources\Catalog\SyncFromCloud;
use Filament\Resources\Pages\ManageRecords;

class ManageRegions extends ManageRecords
{
    protected static string $resource = RegionResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncFromCloud::make()];
    }
}
