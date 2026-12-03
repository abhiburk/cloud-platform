<?php

namespace App\Filament\Resources\LegalDocuments\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLegalDocuments extends ListRecords
{
    use DescribedList;

    protected static string $resource = LegalDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->modalWidth('5xl')->mutateDataUsing(fn (array $data): array => LegalDocumentResource::body($data)),
        ];
    }
}
