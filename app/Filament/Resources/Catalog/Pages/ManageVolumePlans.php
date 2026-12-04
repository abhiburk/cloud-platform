<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\VolumePlanResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageVolumePlans extends ManageRecords
{
    use DescribedList;

    protected static string $resource = VolumePlanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New volume plan')];
    }
}
