<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\FromCloud;
use App\Filament\Support\ProductBulkActions;
use App\Filament\Support\PublishCatalog;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;

/**
 * Network offerings (CloudStack): what a network's router does, and the CloudBill price a network of it is sold at,
 * hourly and/or for a fixed term, like sizes. Offered only with a price.
 */
class NetworkOfferingResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = NetworkOffering::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShare;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Network types';

    protected static ?string $modelLabel = 'network type';

    protected static ?string $pluralModelLabel = 'Network types';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'What customers create: private network types (Standard, Locked-down outbound…) and VPC types, each with its CloudBill price. Open a type to choose the cloud offering it uses in each region.';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')->label('Kind')->options(NetworkOffering::KINDS)->default('isolated')->required()->native(false)->visibleOn('create')->live()
                ->afterStateUpdated(fn (Set $set) => $set('cloud_offering_id', null))
                ->helperText('Isolated: own router and range. L2: no router or DHCP. Shared: a network your team created in the cloud for many customers (free to join). VPC: tiers inside, the region\'s tier offering.'),
            // Its cloud offering (a VPC offering, an isolated or L2 network offering, or the shared network itself): services come with it.
            FromCloud::section(fn (Get $get): InventoryKind => match ($get('kind')) {
                'vpc' => InventoryKind::VpcOfferings, 'shared' => InventoryKind::SharedNetworks, default => InventoryKind::NetworkOfferings,
            }, function (InventoryItem $i, Set $set): bool {
                $set('name', $i->name);
                $set('services', array_values(array_filter(array_map('trim', explode(',', (string) ($i->details['Services'] ?? ''))))));

                return false;
            }, fn (InventoryItem $i, Get $get): bool => match ($get('kind')) {
                'isolated' => strcasecmp((string) ($i->details['Type'] ?? ''), 'Isolated') === 0 && in_array($i->details['For VPC'] ?? false, [false, 'false', 'no', ''], true),
                'l2' => strcasecmp((string) ($i->details['Type'] ?? ''), 'L2') === 0,
                default => true,
            }),
            Hidden::make('services')->default([])->visibleOn('create'),
            TextInput::make('name')->required()->maxLength(100)->placeholder('Standard network'),
            TextInput::make('code')->required()->maxLength(60)->regex('/^[a-z0-9][a-z0-9_.-]*$/')->unique(ignoreRecord: true)->visibleOn('create')->helperText('Never changes.'),
            Toggle::make('egress_default_allow')->label('Outbound traffic allowed by default')->default(true)
                ->helperText('As its network offering in the cloud: customers add egress rules to limit (allowed) or open (denied) outbound traffic.'),
            Textarea::make('description')->maxLength(500)->rows(2),
            TextInput::make('sort')->numeric()->default(0),
            Select::make('price')->columnSpanFull()->hidden(fn (?NetworkOffering $record, Get $get): bool => ($record->kind ?? $get('kind')) === 'shared')->label('Hourly price (pay as you go)')->options(fn (): array => array_map(fn (array $o): string => $o['label'], SizeResource::priceOptions()))
                ->searchable()->live()->helperText('A usage price on a network-hours meter.'),
            Select::make('term_offering')->columnSpanFull()->hidden(fn (?NetworkOffering $record, Get $get): bool => ($record->kind ?? $get('kind')) === 'shared')->label('Monthly / yearly price (fixed term)')->options(fn (): array => SizeResource::termOfferings())->searchable()->nullable()->live()
                ->helperText('A separate offering from the hourly one, or CloudBill would charge both.'),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (?NetworkOffering $record, Get $get): bool => ($record->kind ?? $get('kind')) !== 'shared' && blank($get('price')) && blank($get('term_offering'))),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->recordUrl(fn (NetworkOffering $record): string => static::getUrl('view', ['record' => $record]))->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (NetworkOffering $o) => $o->code),
            TextColumn::make('kind')->badge()->formatStateUsing(fn (string $state): string => NetworkOffering::KINDS[$state] ?? $state)->color(fn (string $state): string => $state === 'vpc' ? 'info' : 'gray'),
            TextColumn::make('services')->badge()->separator(',')->limitList(4),
            IconColumn::make('egress_default_allow')->label('Outbound allowed')->boolean(),
            TextColumn::make('cloudbill_offering')->label('Hourly price')->placeholder('—')->fontFamily('mono'),
            TextColumn::make('term_offering')->label('Fixed term')->placeholder('—')->fontFamily('mono'),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (NetworkOffering $o) => $o->kind !== NetworkOffering::SHARED && $o->priceReference() === null && $o->term_offering === null),
            TextColumn::make('regions')->label('Regions')->badge()
                ->state(fn (NetworkOffering $o): string => ($n = ProductOffering::query()->where('product_type', ProductOffering::NETWORK_TYPE)->where('product_id', $o->id)->count()) === 0 ? 'Not available' : "{$n} region".($n === 1 ? '' : 's'))
                ->color(fn (string $state): string => $state === 'Not available' ? 'warning' : 'gray'),
        ])->filters([SelectFilter::make('kind')->options(NetworkOffering::KINDS)])->toolbarActions([ProductBulkActions::group()])->recordActions([
            EditAction::make()->after(fn () => PublishCatalog::soon())
                ->mutateRecordDataUsing(fn (array $data, NetworkOffering $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageNetworkOfferings::route('/'), 'view' => Pages\ViewNetworkOffering::route('/{record}')];
    }
}
