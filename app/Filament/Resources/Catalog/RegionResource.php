<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Clouds;
use Modules\Infrastructure\Domain\Cloud;
use Throwable;

/** Regions (provider zones) customers can choose. New ones are hidden until enabled. */
class RegionResource extends Resource
{
    protected static ?string $model = Region::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAsiaAustralia;

    protected static string|\UnitEnum|null $navigationGroup = 'Infrastructure';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Where customers create resources. Each region runs on one cloud, in one of its places; create them here or import a cloud\'s places, then offer them.';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            // Where it runs (ADMIN_PLAN §3): the cloud, then its place there, read live from the cloud. Fixed once created.
            Select::make('cloud_id')->label('Cloud')->required()->live()->native(false)
                ->options(fn (): array => Cloud::query()->orderBy('name')->get()->mapWithKeys(fn (Cloud $c): array => [$c->id => $c->name.' · '.$c->type->label()])->all())
                ->disableOptionWhen(fn (string $value): bool => ! (Cloud::query()->whereKey($value)->first()?->type->hasConnector() ?? false))
                ->afterStateUpdated(fn (Set $set) => $set('provider_zone_id', null))
                ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated(fn (string $operation): bool => $operation === 'create'),
            Select::make('provider_zone_id')->label(fn (Get $get): string => 'Place in the cloud ('.(Cloud::query()->whereKey($get('cloud_id'))->first()?->type->placeLabel() ?? 'zone').')')
                ->required()->native(false)->options(fn (Get $get, ?Region $record): array => self::freePlaces($get('cloud_id'), $record))
                ->helperText('From the cloud now; places already used by another region are left out.')
                ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('code')->required()->maxLength(40)->regex('/^[a-z0-9][a-z0-9-]*$/')->unique(ignoreRecord: true)
                ->placeholder('in-mum-1')->helperText('Lower case, digits and dashes; used in the API.')
                ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('name')->required()->maxLength(100)->helperText('Shown to customers, e.g. "Mumbai 1".'),
            TextInput::make('location')->maxLength(100)->placeholder('Mumbai, India'),
            TextInput::make('country_code')->label('Country')->length(2)->regex('/^[A-Za-z]{2}$/')->placeholder('IN')
                ->dehydrateStateUsing(fn (?string $state) => $state === null || $state === '' ? null : strtoupper($state))
                ->helperText('Two-letter ISO code (IN, SG, DE…); customers see its flag.'),
            TextInput::make('sort')->numeric()->default(0),
            Toggle::make('is_enabled')->label('Offered to customers'),
        ]);
    }

    /** @return array<string, string> the cloud's places not used by another region (and this region's own) */
    public static function freePlaces(mixed $cloudId, ?Region $record = null): array
    {
        $cloud = is_string($cloudId) ? Cloud::query()->whereKey($cloudId)->first() : null;
        if ($cloud === null || ! $cloud->type->hasConnector()) {
            return [];
        }
        try {
            $places = app(Clouds::class)->places($cloud);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
        $used = Region::query()->where('cloud_id', $cloud->id)->when($record?->id, fn ($q, string $own) => $q->whereKeyNot($own))->pluck('provider_zone_id')->all();

        return array_diff_key($places, array_flip($used));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Region $r) => $r->location),
            TextColumn::make('code')->fontFamily('mono'),
            TextColumn::make('cloud.name')->label('Cloud')->placeholder('—'),
            TextColumn::make('country_code')->label('Country')->placeholder('—'),
            TextColumn::make('images_count')->counts(['images' => fn ($q) => $q->where('is_enabled', true)->whereNull('missing_at')])->label('Images offered'),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Region $r) => $r->missing_at !== null),
            TextColumn::make('missing_at')->label('In the cloud')->badge()->state(fn (Region $r) => $r->missing_at === null ? 'Present' : 'Gone')
                ->color(fn (string $state) => $state === 'Gone' ? 'danger' : 'gray'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageRegions::route('/')];
    }
}
