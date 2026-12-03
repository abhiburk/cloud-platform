<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\NetworkOffering;

/**
 * Network offerings (CloudStack): what a network's router does, and the CloudBill price a network of it is sold at,
 * hourly and/or for a fixed term, like sizes. Offered only with a price.
 */
class NetworkOfferingResource extends Resource
{
    protected static ?string $model = NetworkOffering::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShare;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalog';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Network types customers can create, and the CloudBill price each is sold at.';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            Textarea::make('description')->maxLength(500)->rows(2),
            TextInput::make('sort')->numeric()->default(0),
            Select::make('price')->columnSpanFull()->label('Hourly price (pay as you go)')->options(fn (): array => array_map(fn (array $o): string => $o['label'], SizeResource::priceOptions()))
                ->searchable()->live()->helperText('A usage price on a network-hours meter.'),
            Select::make('term_offering')->columnSpanFull()->label('Monthly / yearly price (fixed term)')->options(fn (): array => SizeResource::termOfferings())->searchable()->nullable()->live()
                ->helperText('A separate offering from the hourly one, or CloudBill would charge both.'),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (Get $get): bool => blank($get('price')) && blank($get('term_offering'))),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (NetworkOffering $o) => $o->code),
            TextColumn::make('services')->badge()->separator(','),
            IconColumn::make('egress_default_allow')->label('Outbound allowed')->boolean(),
            TextColumn::make('cloudbill_offering')->label('Hourly price')->placeholder('—')->fontFamily('mono'),
            TextColumn::make('term_offering')->label('Fixed term')->placeholder('—')->fontFamily('mono'),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (NetworkOffering $o) => $o->missing_at !== null || ($o->priceReference() === null && $o->term_offering === null)),
        ])->recordActions([
            EditAction::make()
                ->mutateRecordDataUsing(fn (array $data, NetworkOffering $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageNetworkOfferings::route('/')];
    }
}
