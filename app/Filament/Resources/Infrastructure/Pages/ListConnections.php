<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Infrastructure\ConnectionResource;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;

class ListConnections extends ListRecords
{
    use DescribedList;

    protected static string $resource = ConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New connection')->modalHeading('New connection')
            ->using(fn (array $data): Connection => Connection::query()->create(ConnectionResource::withCredentials($data)))
            ->after(function (Connection $record, Connections $connections): void {
                $ok = $connections->check($record->load('provider'));
                Notification::make()->{$ok ? 'success' : 'warning'}()->title($ok ? 'Connected' : 'Saved, not connected')->body($ok ? null : $record->last_error)->send();
            })];
    }
}
