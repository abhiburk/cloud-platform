<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team\Pages;

use App\Filament\Resources\Concerns\DescribedList;
use App\Filament\Resources\Team\EmailTemplateResource;
use Filament\Resources\Pages\ListRecords;
use Modules\Notifications\Application\EmailCatalog;

class ListEmailTemplates extends ListRecords
{
    use DescribedList;

    protected static string $resource = EmailTemplateResource::class;

    public function mount(): void
    {
        EmailCatalog::sync();   // emails added by a release appear with their default text
        parent::mount();
    }
}
