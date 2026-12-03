<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Support\HelpTopicResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageHelpTopics extends ManageRecords
{
    use DescribedList;

    protected static string $resource = HelpTopicResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New topic')];
    }
}
