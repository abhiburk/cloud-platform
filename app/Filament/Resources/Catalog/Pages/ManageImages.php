<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\ImageResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

class ManageImages extends ManageRecords
{
    use DescribedList;

    protected static string $resource = ImageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // A quick start: an image per template name in the connection's regions, each region using its template.
            Action::make('importImages')->label('Import images')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->modalDescription('For each template in the zones of the connection\'s regions: the image of that name (new ones hidden) uses it in that region. Then set the OS, sign-in details and offer them.')
                ->schema([Select::make('connection_id')->label('Connection')->required()->native(false)
                    ->options(fn (): array => Connection::query()->where('status', 'connected')->orderBy('name')->pluck('name', 'id')->all())])
                ->action(function (array $data, CatalogSync $sync): void {
                    try {
                        $added = $sync->importImages(Connection::query()->with('provider')->whereKey($data['connection_id'])->firstOrFail());
                        Notification::make()->success()->title($added === 0 ? 'No new images; templates mapped where missing' : "{$added} image(s) added, hidden")->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('The cloud could not be reached')->send();
                    }
                }),
            CreateAction::make()->label('New image'),
        ];
    }
}
