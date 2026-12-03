<?php

declare(strict_types=1);

namespace App\Filament\Resources\Quotas\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Quotas\QuotaTierResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageQuotaTiers extends ManageRecords
{
    use DescribedList;

    protected static string $resource = QuotaTierResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New tier')];
    }
}
