<?php

declare(strict_types=1);

namespace App\Filament\Resources\Announcements\Pages;

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAnnouncements extends ManageRecords
{
    use DescribedList;

    protected static string $resource = AnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New announcement')->modalWidth('4xl')
            ->mutateDataUsing(fn (array $data): array => [...$data, 'status' => 'draft', 'created_by' => auth('staff')->id()])
            ->successNotificationTitle('Saved as a draft: publish it from the list')];
    }
}
