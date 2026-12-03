<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Region;

/** Regions (provider zones) customers can choose. New ones are hidden until enabled. */
class RegionResource extends Resource
{
    protected static ?string $model = Region::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAsiaAustralia;

    protected static string|\UnitEnum|null $navigationGroup = 'Infrastructure';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Where customers create resources. Regions come from the cloud; show, rename, order them and set their country here.';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100)->helperText('Shown to customers, e.g. "Mumbai 1".'),
            TextInput::make('location')->maxLength(100)->placeholder('Mumbai, India'),
            TextInput::make('country_code')->label('Country')->length(2)->regex('/^[A-Za-z]{2}$/')->placeholder('IN')
                ->dehydrateStateUsing(fn (?string $state) => $state === null || $state === '' ? null : strtoupper($state))
                ->helperText('Two-letter ISO code (IN, SG, DE…); customers see its flag.'),
            TextInput::make('sort')->numeric()->default(0),
            Toggle::make('is_enabled')->label('Offered to customers'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Region $r) => $r->location),
            TextColumn::make('code')->fontFamily('mono'),
            TextColumn::make('country_code')->label('Country')->placeholder('—'),
            TextColumn::make('images_count')->counts(['images' => fn ($q) => $q->where('is_enabled', true)->whereNull('missing_at')])->label('Images offered'),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Region $r) => $r->missing_at !== null),
            TextColumn::make('missing_at')->label('Provider')->badge()->state(fn (Region $r) => $r->missing_at === null ? 'Available' : 'Gone')
                ->color(fn (string $state) => $state === 'Gone' ? 'danger' : 'gray'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageRegions::route('/')];
    }
}
