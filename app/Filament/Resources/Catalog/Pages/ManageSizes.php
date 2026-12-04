<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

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
use Modules\Catalog\Domain\PlanTier;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

class ManageSizes extends ManageRecords
{
    use DescribedList;

    protected static string $resource = SizeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // A quick start: a hidden plan per compute offering of a connection, mapped in its regions.
            Action::make('importPlans')->label('Import as plans')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->modalDescription('Adds a hidden plan for each fixed compute offering of the connection that no plan uses yet, available in the connection\'s regions. Then price, rename and offer them.')
                ->schema([
                    Select::make('connection_id')->label('Connection')->required()->native(false)
                        ->options(fn (): array => Connection::query()->where('status', 'connected')->orderBy('name')->pluck('name', 'id')->all()),
                    Select::make('tier_id')->label('Into category › tier')->required()->native(false)
                        ->options(fn (): array => PlanTier::query()->with('category')->get()->mapWithKeys(fn (PlanTier $t): array => [$t->id => $t->label()])->all()),
                ])
                ->action(function (array $data, CatalogSync $sync): void {
                    try {
                        $added = $sync->importPlans(Connection::query()->with('provider')->whereKey($data['connection_id'])->firstOrFail(), PlanTier::query()->whereKey($data['tier_id'])->firstOrFail());
                        Notification::make()->success()->title($added === 0 ? 'Nothing new' : "{$added} plan(s) added, hidden")->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('The cloud could not be reached')->send();
                    }
                }),
            PublishCatalog::action(),
            CreateAction::make()->after(fn () => PublishCatalog::soon())->label('New plan')->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data))
                ->using(fn (array $data, string $model): Model => FromCloud::create($model, $data)),
        ];
    }
}
