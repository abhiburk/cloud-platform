<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

/** One kind of a connection's inventory, read live from the cloud (cached a few minutes; Refresh reads again). */
class InventoryTable extends TableWidget
{
    public string $connectionId = '';

    public string $kind = '';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    public ?string $failure = null;

    public function table(Table $table): Table
    {
        return $table->heading(null)->paginated([10, 25, 50])->defaultPaginationPageOption(10)
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('name')->weight('semibold')->searchable(),
                TextColumn::make('details')->label('Details')->wrap(),
                TextColumn::make('id')->label('ID in the cloud')->fontFamily('mono')->copyable()->limit(24),
            ])
            ->headerActions([Action::make('refresh')->label('Refresh')->icon('heroicon-o-arrow-path')->color('gray')->link()
                ->action(function (Connections $connections): void {
                    $connections->forget(Connection::query()->with('provider')->findOrFail($this->connectionId));
                })])
            ->emptyStateHeading(fn (): string => $this->failure ?? 'The cloud has none in this domain');
    }

    /** @return array<string, array{id: string, name: string, details: string}> */
    private function rows(): array
    {
        $connection = Connection::query()->with('provider')->find($this->connectionId);
        if (! $connection instanceof Connection) {
            return [];
        }
        try {
            $items = app(Connections::class)->inventory($connection, InventoryKind::from($this->kind));
        } catch (Throwable $exception) {
            $this->failure = 'Could not read it from the cloud: '.$exception->getMessage();

            return [];
        }
        $rows = [];
        foreach ($items as $item) {
            /** @var InventoryItem $item */
            $rows[$item->id] = ['id' => $item->id, 'name' => $item->name,
                'details' => implode(' · ', array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($item->details), $item->details))];
        }

        return $rows;
    }
}
