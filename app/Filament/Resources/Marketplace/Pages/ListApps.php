<?php

declare(strict_types=1);

namespace App\Filament\Resources\Marketplace\Pages;

use App\Filament\Resources\Marketplace\AppResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListApps extends ListRecords
{
    protected static string $resource = AppResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New app')];
    }
}
