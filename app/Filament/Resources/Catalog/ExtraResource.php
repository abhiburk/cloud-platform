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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Extra;

/** Options billed on their own next to a machine (public IPv4). Offered only with a CloudBill price, like sizes. */
class ExtraResource extends Resource
{
    protected static ?string $model = Extra::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Machine options';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('description')->maxLength(255),
            Select::make('price')->label('CloudBill price')->options(fn (): array => array_map(fn (array $o): string => $o['label'], SizeResource::priceOptions()))
                ->searchable()->live(),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (Get $get): bool => blank($get('price')))->helperText('Needs a CloudBill price.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Extra $e) => $e->description),
            TextColumn::make('cloudbill_offering')->label('CloudBill price')->placeholder('No price yet')->fontFamily('mono')
                ->description(fn (Extra $e) => $e->price_unit === null ? null : 'per '.$e->price_unit),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Extra $e) => $e->priceReference() === null),
        ])->recordActions([
            EditAction::make()
                ->mutateRecordDataUsing(fn (array $data, Extra $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageExtras::route('/')];
    }
}
