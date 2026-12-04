<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Catalog\StorageClassResource;
use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Support\FromCloud;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\Extra;

class ManageStorageClasses extends ManageRecords
{
    use DescribedList;

    protected static string $resource = StorageClassResource::class;

    protected function getHeaderActions(): array
    {
        return [PublishCatalog::action(), CreateAction::make()->after(fn () => PublishCatalog::soon())->label('New storage plan')
            ->mutateDataUsing(fn (array $data): array => [...SizeResource::fromForm($data), 'kind' => Extra::VOLUME, 'quantity_basis' => 'gb'])
            ->using(fn (array $data, string $model): Model => FromCloud::create($model, $data))];
    }
}
