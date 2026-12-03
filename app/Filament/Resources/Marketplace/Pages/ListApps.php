<?php

declare(strict_types=1);

namespace App\Filament\Resources\Marketplace\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Marketplace\AppResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Marketplace\Domain\App;

class ListApps extends ListRecords
{
    use DescribedList;

    protected static string $resource = AppResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New app')->modalWidth('5xl')->using(fn (array $data): App => AppResource::save(new App, $data))];
    }
}
