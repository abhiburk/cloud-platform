<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Catalog\StorageClassResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Modules\Catalog\Domain\Extra;

class ManageStorageClasses extends ManageRecords
{
    use DescribedList;

    protected static string $resource = StorageClassResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New storage class')
            ->mutateDataUsing(fn (array $data): array => [...SizeResource::fromForm($data), 'kind' => Extra::VOLUME, 'quantity_basis' => 'gb'])];
    }
}
