<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\PlanCategoryResource;
use App\Filament\Resources\Concerns\DescribedList;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePlanCategories extends ManageRecords
{
    use DescribedList;

    protected static string $resource = PlanCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New category')];
    }
}
