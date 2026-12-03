<?php

declare(strict_types=1);

namespace App\Filament\Resources\Support\Pages;

use App\Filament\Resources\Support\HelpArticleResource;
use Filament\Resources\Pages\CreateRecord;

class CreateHelpArticle extends CreateRecord
{
    protected static string $resource = HelpArticleResource::class;
}
