<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\ExtraResource;
use App\Filament\Resources\Catalog\SizeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Modules\Catalog\Domain\Extra;

class ManageExtras extends ManageRecords
{
    protected static string $resource = ExtraResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New add-on')->mutateDataUsing(fn (array $data): array => [...SizeResource::fromForm($data), 'kind' => Extra::ADDON])];
    }
}
