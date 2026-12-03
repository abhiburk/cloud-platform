<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Infrastructure\ProviderResource;
use Filament\Resources\Pages\ManageRecords;

class ManageProviders extends ManageRecords
{
    use DescribedList;

    protected static string $resource = ProviderResource::class;
}
