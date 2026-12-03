<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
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
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

/** Regions (provider zones) customers can choose. New ones are hidden until enabled. */
class RegionResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Region::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAsiaAustralia;

    protected static string|\UnitEnum|null $navigationGroup = 'Infrastructure';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Where customers create resources. Each region runs on a connection, in one of its zones; create them here or import a connection\'s zones, then offer them.';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            // Where it runs (ADMIN_PLAN §3): the connection, then its zone, read live from the cloud. Fixed once created.
            Select::make('connection_id')->label('Connection')->required()->live()->native(false)
                ->options(fn (): array => Connection::query()->with('provider')->where('is_active', true)->where('status', 'connected')->orderBy('name')->get()
                    ->filter(fn (Connection $c): bool => $c->offers('virtual_machines'))->mapWithKeys(fn (Connection $c): array => [$c->id => $c->name.' · '.$c->provider->name])->all())
                ->helperText('Active, connected connections that provide virtual machines.')
                ->afterStateUpdated(fn (Set $set) => $set('provider_zone_id', null))
                ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated(fn (string $operation): bool => $operation === 'create'),
            Select::make('provider_zone_id')->label(fn (Get $get): string => is_string($get('connection_id')) ? (Connection::query()->with('provider')->whereKey($get('connection_id'))->first()?->provider->definition()->placeLabel ?? 'Zone') : 'Zone')
                ->required()->native(false)->options(fn (Get $get, ?Region $record): array => self::freePlaces($get('connection_id'), $record))
                ->helperText('From the cloud now; zones already used by another region are left out.')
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
            FileUpload::make('icon_path')->label('Icon (optional)')->image()->disk('public')->directory('region-icons')
                ->acceptedFileTypes(['image/png', 'image/svg+xml', 'image/webp'])->maxSize(256)->helperText('Shown to customers instead of the country\'s flag.'),
            Toggle::make('is_enabled')->label('Offered to customers'),
        ]);
    }

    /** @return array<string, string> the connection's zones not used by another region (and this region's own) */
    public static function freePlaces(mixed $connectionId, ?Region $record = null): array
    {
        $connection = is_string($connectionId) ? Connection::query()->with('provider')->whereKey($connectionId)->first() : null;
        if ($connection === null) {
            return [];
        }
        try {
            $places = app(Connections::class)->places($connection);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
        $used = Region::query()->where('connection_id', $connection->id)->when($record?->id, fn ($q, string $own) => $q->whereKeyNot($own))->pluck('provider_zone_id')->all();

        return array_diff_key($places, array_flip($used));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->recordUrl(fn (Region $r): string => static::getUrl('view', ['record' => $r]))->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Region $r) => $r->location),
            TextColumn::make('code')->fontFamily('mono'),
            TextColumn::make('connection.name')->label('Connection')->placeholder('—'),
            TextColumn::make('country_code')->label('Country')->placeholder('—'),
            TextColumn::make('images_count')->counts(['images' => fn ($q) => $q->where('is_enabled', true)->whereNull('missing_at')])->label('Images offered'),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Region $r) => $r->missing_at !== null),
            TextColumn::make('missing_at')->label('In the cloud')->badge()->state(fn (Region $r) => $r->missing_at === null ? 'Present' : 'Gone')
                ->color(fn (string $state) => $state === 'Gone' ? 'danger' : 'gray'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageRegions::route('/'), 'view' => Pages\ViewRegion::route('/{record}')];
    }
}
