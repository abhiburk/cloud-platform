<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Support\SavedReplyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSavedReplies extends ManageRecords
{
    use DescribedList;

    protected static string $resource = SavedReplyResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New saved reply')];
    }
}
