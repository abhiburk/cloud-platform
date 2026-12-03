<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\RegionResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Domain\Cloud;
use Throwable;

class ManageRegions extends ManageRecords
{
    use DescribedList;

    protected static string $resource = RegionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')->label('Import from cloud')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->modalDescription('Adds a hidden region for each place of the cloud that is not a region yet; then rename, set the country and offer each one.')
                ->schema([Select::make('cloud_id')->label('Cloud')->required()->native(false)
                    ->options(fn (): array => Cloud::query()->orderBy('name')->get()->filter(fn (Cloud $c): bool => $c->type->hasConnector())->pluck('name', 'id')->all())])
                ->action(function (array $data, CatalogSync $sync): void {
                    try {
                        $added = $sync->import(Cloud::query()->whereKey($data['cloud_id'])->firstOrFail());
                        Notification::make()->success()->title($added === 0 ? 'Nothing new' : "{$added} region(s) added, hidden")->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('The cloud could not be reached')->send();
                    }
                }),
            CreateAction::make()->label('New region')->modalHeading('New region'),
        ];
    }
}
