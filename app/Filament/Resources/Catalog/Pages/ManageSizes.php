<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Catalog\SyncFromCloud;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Resources\Pages\ManageRecords;

class ManageSizes extends ManageRecords
{
    use DescribedList;

    protected static string $resource = SizeResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncFromCloud::make()];
    }
}
