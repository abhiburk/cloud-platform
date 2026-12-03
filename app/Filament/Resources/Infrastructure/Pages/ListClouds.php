<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Infrastructure\CloudResource;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Modules\Infrastructure\Application\Clouds;
use Modules\Infrastructure\Domain\Cloud;

class ListClouds extends ListRecords
{
    use DescribedList;

    protected static string $resource = CloudResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Connect a cloud')->modalHeading('Connect a cloud')
            ->using(fn (array $data): Cloud => Cloud::query()->create(CloudResource::withCredentials($data)))
            ->after(function (Cloud $record, Clouds $clouds): void {
                $ok = $clouds->check($record);
                Notification::make()->{$ok ? 'success' : 'warning'}()->title($ok ? 'Connected' : 'Saved, not connected')->body($ok ? null : $record->last_error)->send();
            })];
    }
}
