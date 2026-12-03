<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Catalog\RegionResource;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Catalog\Domain\Region;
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
                TextColumn::make('region')->label('Region')->placeholder('Not used')->visible($this->kind === InventoryKind::Zones->value)
                    ->url(fn (array $record): ?string => isset($record['region_id']) ? RegionResource::getUrl('view', ['record' => $record['region_id']]) : null),
                TextColumn::make('id')->label('ID in the cloud')->fontFamily('mono')->copyable()->limit(24)->toggleable(isToggledHiddenByDefault: $this->kind === InventoryKind::Zones->value),
            ])
            ->recordActions($this->kind === InventoryKind::Zones->value ? [$this->useAsRegion()] : [])
            ->headerActions([Action::make('refresh')->label('Refresh')->icon('heroicon-o-arrow-path')->color('gray')->link()
                ->action(function (Connections $connections): void {
                    $connections->forget(Connection::query()->with('provider')->findOrFail($this->connectionId));
                })])
            ->emptyStateHeading(fn (): string => $this->failure ?? 'The cloud has none in this domain');
    }

    /** A zone becomes a region (one to one), hidden until the tenant offers it. */
    private function useAsRegion(): Action
    {
        return Action::make('useAsRegion')->label('Use as region')->icon('heroicon-o-plus')->button()->size('sm')->color('gray')
            ->visible(fn (array $record): bool => ! isset($record['region_id']))
            ->modalHeading(fn (array $record): string => "New region on {$record['name']}")
            ->fillForm(fn (array $record): array => ['code' => Str::slug($record['name']), 'name' => $record['name']])
            ->schema([
                TextInput::make('code')->required()->maxLength(40)->regex('/^[a-z0-9][a-z0-9-]*$/')->rules([Rule::unique('catalog_regions', 'code')])->helperText('Lower case, digits and dashes; used in the API.'),
                TextInput::make('name')->label('Name customers see')->required()->maxLength(100),
                TextInput::make('location')->maxLength(100)->placeholder('Mumbai, India'),
                TextInput::make('country_code')->label('Country')->length(2)->regex('/^[A-Za-z]{2}$/')->placeholder('IN')
                    ->dehydrateStateUsing(fn (?string $state): ?string => $state === null || $state === '' ? null : strtoupper($state)),
            ])
            ->action(function (array $record, array $data): void {
                $region = Region::query()->create([...$data, 'connection_id' => $this->connectionId, 'provider_zone_id' => $record['id'], 'is_enabled' => false]);
                Notification::make()->success()->title("{$region->name} added, hidden")->body('Set its services, then offer it.')
                    ->actions([Action::make('open')->label('Open the region')->url(RegionResource::getUrl('view', ['record' => $region]))])->send();
            });
    }

    /** @return array<string, array<string, string>> */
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
        $regions = Region::query()->where('connection_id', $connection->id)->get()->keyBy('provider_zone_id');
        $rows = [];
        foreach ($items as $item) {
            /** @var InventoryItem $item */
            $rows[$item->id] = ['id' => $item->id, 'name' => $item->name,
                'details' => implode(' · ', array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($item->details), $item->details))];
            if ($this->kind === InventoryKind::Zones->value && ($region = $regions[$item->id] ?? null) !== null) {
                $rows[$item->id] += ['region' => $region->name.($region->is_enabled ? '' : ' (hidden)'), 'region_id' => $region->id];
            }
        }

        return $rows;
    }
}
