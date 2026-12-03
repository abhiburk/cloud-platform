<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Widgets\RelatedRecordsTable;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * Profile layout (as CloudBill's admin, for people and accounts): a profile card on the left, tabs of related records
 * on the right. The card is resources/views/filament/record-card.blade.php; tabs are RelatedRecordsTable scopes.
 */
abstract class ProfileRecordPage extends ViewRecord
{
    /** @return array<string, mixed> data for the record card */
    abstract protected function card(): array;

    /** @return list<array{0: string, 1: string, 2?: int|null, 3?: class-string}> [scope, label, badge, table widget (default RelatedRecordsTable)] */
    abstract protected function tabs(): array;

    public function content(Schema $schema): Schema
    {
        $owner = (string) $this->getRecord()->getKey();
        $tabs = array_map(static fn (array $t): Tab => Tab::make($t[1])->badge($t[2] ?? null)
            ->schema([Livewire::make($t[3] ?? RelatedRecordsTable::class, ['scope' => $t[0], 'ownerId' => $owner])->lazy()->key(str_replace('.', '-', $t[0]))]), $this->tabs());

        return $schema->components([
            Grid::make(['default' => 1, 'xl' => 12])->schema([
                View::make('filament.record-card')->viewData($this->card())->columnSpan(['default' => 1, 'xl' => 4]),
                Tabs::make('related')->contained(false)->columnSpan(['default' => 1, 'xl' => 8])->tabs($tabs),
            ]),
        ]);
    }

    /** Up to two initials of a name. */
    protected static function initials(string $name): string
    {
        $words = preg_split('/[\s.\-_]+/', trim($name)) ?: [];

        return implode('', array_map(static fn (string $w): string => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(array_values(array_filter($words)), 0, 2)));
    }
}
