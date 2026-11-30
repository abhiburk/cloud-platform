<?php

declare(strict_types=1);

namespace App\Filament\Resources\LegalDocuments\Pages;

use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use Filament\Resources\Pages\EditRecord;
use Modules\Site\Domain\LegalDocument;

class EditLegalDocument extends EditRecord
{
    protected static string $resource = LegalDocumentResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        // Published versions never change; a change is a new version.
        abort_if($this->getRecord() instanceof LegalDocument && $this->getRecord()->isPublished(), 403, 'Published versions cannot be changed. Create a new version.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return LegalDocumentResource::body($data);
    }
}
