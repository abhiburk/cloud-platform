<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Widgets\RelatedRecordsTable;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Detail layout for configuration records (as CloudBill's admin): a summary card (icon, chips, description, key
 * figures, details grid), then one card per related table (title, description, count) with the table inside.
 */
abstract class DetailRecordPage extends ViewRecord
{
    /**
     * Data for resources/views/filament/detail-summary.blade.php.
     *
     * @return array{icon: string, chips: list<array{0: string, 1: string|null}>, description?: string|null,
     *     stats: list<array{0: int|string, 1: string, 2?: string|null}>, details: list<array{0: string, 1: string|list<string>}>}
     */
    abstract protected function summary(): array;

    /** @return list<array{scope: string, title: string, description: string, icon: string, count?: int|null}> */
    abstract protected function sections(): array;

    public function content(Schema $schema): Schema
    {
        $owner = (string) $this->getRecord()->getKey();

        return $schema->components([
            View::make('filament.detail-summary')->viewData($this->summary()),
            ...array_map(static fn (array $s): Section => Section::make(isset($s['count']) ? new HtmlString(e($s['title']).' <span class="cb-count">'.e((string) $s['count']).'</span>') : $s['title'])
                ->description($s['description'])->icon($s['icon'])->compact()->extraAttributes(['class' => 'cb-detail-section'])
                ->schema([Livewire::make(RelatedRecordsTable::class, ['scope' => $s['scope'], 'ownerId' => $owner])->key(str_replace('.', '-', $s['scope']))]),
                $this->sections()),
        ]);
    }
}
