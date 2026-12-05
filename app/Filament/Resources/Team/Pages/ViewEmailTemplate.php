<?php

declare(strict_types=1);

namespace App\Filament\Resources\Team\Pages;

use App\Filament\Resources\DetailRecordPage;
use App\Filament\Resources\Team\EmailTemplateResource;
use Filament\Actions\ActionGroup;
use LogicException;
use Modules\Notifications\Application\EmailCatalog;
use Modules\Notifications\Application\EmailTemplates;
use Modules\Notifications\Domain\EmailTemplate;

/** One email (as CloudBill's notification template page): its subject, when it is sent, its wording and variables. */
class ViewEmailTemplate extends DetailRecordPage
{
    protected static string $resource = EmailTemplateResource::class;

    public function getTitle(): string
    {
        return $this->template()->name;
    }

    protected function summary(): array
    {
        $t = $this->template();
        $default = EmailCatalog::all()[$t->key] ?? null;
        $sample = EmailTemplates::render($t->key, $default['variables'] ?? []);   // with sample values
        $text = $sample['text'];

        return [
            'icon' => 'heroicon-o-envelope',
            'chips' => [[$t->category, null], [EmailTemplateResource::customised($t) ? 'Customised' : 'Default', EmailTemplateResource::customised($t) ? 'success' : null],
                [$t->is_live ? 'Sent' : 'Coming with a feature', $t->is_live ? null : 'info']],
            'description' => $sample['subject'],
            'stats' => [[count($default['variables'] ?? []), 'Variables']],
            'details' => [['When it is sent', (string) $t->description], ['Key', $t->key], ['Text (with sample values)', $text]],
        ];
    }

    protected function sections(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [EmailTemplateResource::editAction(), ActionGroup::make(EmailTemplateResource::moreActions())->icon('heroicon-m-ellipsis-vertical')->color('gray')->tooltip('More')];
    }

    private function template(): EmailTemplate
    {
        $record = $this->getRecord();

        return $record instanceof EmailTemplate ? $record : throw new LogicException('Not an email template.');
    }
}
