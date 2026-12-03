<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\RegionService;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Providers\Setting;
use Modules\Infrastructure\Services\Definitions;

/**
 * A region's services (docs/ADMIN_PLAN.md §3a): every service its connection provides, whether the tenant offers it,
 * and its choices in this zone, edited in a side panel with lists read from the cloud.
 */
final class RegionServices
{
    /** @return array{query: \Closure(): Builder<covariant \Illuminate\Database\Eloquent\Model>, columns: list<TextColumn>, sort: string, empty: string, actions: list<Action>, group: Group} RelatedTables spec */
    public static function table(string $regionId): array
    {
        $region = Region::query()->with('connection.provider')->findOrFail($regionId);
        $provided = self::own($region)->services;

        return [
            'query' => fn (): Builder => CloudService::query()->whereIn('key', $provided),
            'sort' => 'sort', 'empty' => 'The region\'s connection provides no services.',
            'group' => Group::make('category')->label('')->getKeyFromRecordUsing(fn (CloudService $s): string => $s->definition()->category)
                ->getTitleFromRecordUsing(fn (CloudService $s): string => Definitions::CATEGORIES[$s->definition()->category])->orderQueryUsing(fn ($query) => $query->orderBy('sort')),
            'columns' => [
                TextColumn::make('label')->label('Service')->weight('semibold')->state(fn (CloudService $s): string => $s->label()),
                TextColumn::make('offered')->label('Offered')->badge()->state(fn (CloudService $s): string => $s->is_enabled ? 'Offered' : 'Not offered')
                    ->color(fn (string $state): string => $state === 'Offered' ? 'success' : 'gray'),
                TextColumn::make('choices')->label('In this region')->wrap()->state(fn (CloudService $s): string => self::summary($region, $s)),
            ],
            'actions' => [self::configure($region)],
        ];
    }

    private static function summary(Region $region, CloudService $service): string
    {
        $definition = $service->definition();
        $row = RegionService::query()->where('region_id', $region->id)->where('service_key', $service->key)->first();
        $parts = [];
        if ($definition->standalone) {
            $parts[] = 'By '.self::connectionFor($region, $row)->name;
        }
        foreach ($definition->settings as $setting) {
            $value = $row?->settings[$setting->key] ?? $setting->default;
            $parts[] = $setting->label.': '.match (true) {
                $value === null || $value === '' || $value === [] => 'not chosen',
                is_array($value) => count($value).' chosen',
                $setting->type === 'choice' => (string) ($setting->choices[(string) $value] ?? $value),
                $setting->type === 'inventory' && $setting->inventory !== null => app(Connections::class)->options(self::connectionFor($region, $row), $setting->inventory)[(string) $value] ?? (string) $value,
                default => (string) $value,
            };
        }

        return $parts === [] ? 'Nothing to choose' : implode(' · ', $parts);
    }

    private static function configure(Region $region): Action
    {
        return Action::make('configure')->label('Configure')->icon('heroicon-o-adjustments-horizontal')
            ->visible(fn (CloudService $record): bool => $record->definition()->settings !== [] || $record->definition()->standalone)
            ->modalHeading(fn (CloudService $record): string => $record->definition()->label.' in '.$region->name)
            ->modalDescription('Lists come from the cloud serving this region.')
            ->fillForm(function (CloudService $record) use ($region): array {
                $row = RegionService::query()->where('region_id', $region->id)->where('service_key', $record->key)->first();

                return ['connection_id' => $row?->connection_id, 'settings' => collect($record->definition()->settings)->mapWithKeys(fn (Setting $s): array => [$s->key => $row?->settings[$s->key] ?? $s->default])->all()];
            })
            ->schema(fn (CloudService $record): array => self::fields($region, $record))
            ->action(function (CloudService $record, array $data) use ($region): void {
                RegionService::query()->updateOrCreate(['region_id' => $region->id, 'service_key' => $record->key], [
                    'connection_id' => $record->definition()->standalone ? ($data['connection_id'] ?? null) : null,
                    'settings' => array_filter((array) ($data['settings'] ?? []), static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []),
                ]);
                Notification::make()->success()->title('Saved')->send();
            });
    }

    /** @return list<Component> */
    private static function fields(Region $region, CloudService $service): array
    {
        $definition = $service->definition();
        $own = self::own($region);
        $connection = static fn (Get $get): Connection => (is_string($get('connection_id')) ? Connection::query()->with('provider')->whereKey($get('connection_id'))->first() : null) ?? $own;
        $fields = [];
        if ($definition->standalone) {
            $fields[] = Select::make('connection_id')->label('Served by')->native(false)->live()->placeholder($own->name.' (the region\'s)')
                ->options(fn (): array => Connection::query()->where('id', '!=', $region->connection_id)->where('status', 'connected')->whereJsonContains('services', $service->key)->pluck('name', 'id')->all());
        }
        foreach ($definition->settings as $s) {
            $name = "settings.{$s->key}";
            $fields[] = match ($s->type) {
                'inventory', 'inventory_multi' => Select::make($name)->label($s->label)->native(false)->searchable()->multiple($s->type === 'inventory_multi')
                    ->options(fn (Get $get): array => $s->inventory === null ? [] : app(Connections::class)->options($connection($get), $s->inventory))->helperText($s->help ?: null),
                'choice' => Select::make($name)->label($s->label)->native(false)->options($s->choices)->helperText($s->help ?: null),
                'boolean' => Toggle::make($name)->label($s->label)->helperText($s->help ?: null),
                default => TextInput::make($name)->label($s->label)->helperText($s->help ?: null),
            };
        }

        return $fields;
    }

    private static function connectionFor(Region $region, ?RegionService $row): Connection
    {
        return ($row?->connection_id === null ? null : Connection::query()->with('provider')->whereKey($row->connection_id)->first()) ?? self::own($region);
    }

    private static function own(Region $region): Connection
    {
        return $region->connection ?? throw new \LogicException("Region {$region->id} has no connection.");
    }
}
