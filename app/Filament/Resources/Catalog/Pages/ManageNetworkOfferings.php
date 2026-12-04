<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\NetworkOfferingResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Support\FromCloud;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

class ManageNetworkOfferings extends ManageRecords
{
    use DescribedList;

    protected static string $resource = NetworkOfferingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importNetworkTypes')->label('Import network types')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->modalDescription('Adds a hidden type for each isolated network offering and VPC offering of the connection that no type uses yet, available in the connection\'s regions. Then price and offer them.')
                ->schema([Select::make('connection_id')->label('Connection')->required()->native(false)
                    ->options(fn (): array => Connection::query()->where('status', 'connected')->orderBy('name')->pluck('name', 'id')->all())])
                ->action(function (array $data, CatalogSync $sync): void {
                    try {
                        $added = $sync->importNetworkTypes(Connection::query()->with('provider')->whereKey($data['connection_id'])->firstOrFail());
                        Notification::make()->success()->title($added === 0 ? 'Nothing new' : "{$added} network type(s) added, hidden")->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('The cloud could not be reached')->send();
                    }
                }),
            PublishCatalog::action(),
            CreateAction::make()->after(fn () => PublishCatalog::soon())->label('New network type')->mutateDataUsing(fn (array $data): array => [...SizeResource::fromForm($data), 'services' => array_values((array) ($data['services'] ?? [])), 'kind' => $data['kind'] ?? 'isolated'])
                ->using(fn (array $data, string $model): Model => FromCloud::create($model, $data)),
        ];
    }
}
