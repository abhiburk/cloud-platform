<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\OperatingSystemResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageOperatingSystems extends ManageRecords
{
    use DescribedList;

    protected static string $resource = OperatingSystemResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New operating system')];
    }
}
