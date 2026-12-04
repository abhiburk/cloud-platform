<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\ExtraResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Support\PublishCatalog;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Modules\Catalog\Domain\Extra;

class ManageExtras extends ManageRecords
{
    use DescribedList;

    protected static string $resource = ExtraResource::class;

    protected function getHeaderActions(): array
    {
        return [PublishCatalog::action(), CreateAction::make()->after(fn () => PublishCatalog::soon())->label('New add-on or service')->mutateDataUsing(fn (array $data): array => [...SizeResource::fromForm($data), 'quantity_basis' => $data['quantity_basis'] ?? 'machine',
            'kind' => in_array($data['kind'] ?? null, [Extra::SERVICE, Extra::ONE_TIME], true) ? $data['kind'] : Extra::ADDON])];
    }
}
