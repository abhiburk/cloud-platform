<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotificationChannels\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\NotificationChannels\NotificationChannelResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Modules\Notifications\Domain\NotificationChannel;

class ManageNotificationChannels extends ManageRecords
{
    use DescribedList;

    protected static string $resource = NotificationChannelResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New channel')
            ->using(function (array $data): NotificationChannel {
                $settings = (array) ($data['settings'] ?? []);
                unset($data['settings']);
                $channel = new NotificationChannel($data);
                $channel->storeSettings($settings);
                $channel->save();
                NotificationChannelResource::oneDefault($channel);

                return $channel;
            })];
    }
}
