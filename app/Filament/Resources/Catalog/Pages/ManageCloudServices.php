<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\CloudServiceResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Resources\Pages\ManageRecords;

class ManageCloudServices extends ManageRecords
{
    use DescribedList;

    protected static string $resource = CloudServiceResource::class;
}
