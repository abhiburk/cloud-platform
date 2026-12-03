<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Support\HelpArticleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListHelpArticles extends ListRecords
{
    use DescribedList;

    protected static string $resource = HelpArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New guide')->modalWidth('4xl')];
    }
}
