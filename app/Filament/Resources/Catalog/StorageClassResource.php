<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\FromCloud;
use App\Filament\Support\ProductBulkActions;
use App\Filament\Support\PublishCatalog;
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
use Illuminate\Database\Eloquent\Builder;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;

/** Storage classes (docs/ADMIN_PLAN.md S3b): SSD, HDD… for volumes, priced per GB, each mapped per region to a disk offering. */
class StorageClassResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Extra::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Storage plans';

    protected static ?string $modelLabel = 'storage plan';

    protected static ?string $pluralModelLabel = 'Storage plans';

    protected static ?int $navigationSort = 3;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Kinds of disk customers choose for volumes (SSD, HDD, NVMe…), priced per GB, in any size. Fixed sizes of a plan are its Volume sizes. Open a plan to choose its custom-size disk offering in each region.';

    /** The kind of priced item, and its type in product_offerings (Backup plans reuse this page with their own). */
    public const string KIND = Extra::VOLUME;

    public const string PRODUCT_TYPE = ProductOffering::STORAGE_CLASS;

    /** Form hints. */
    protected const array EXAMPLES = ['name' => 'SSD', 'summary' => 'Fast SSD storage, 3000 IOPS', 'sort' => 'Smaller first; the first is used for boot disks.'];

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('kind', static::KIND);
    }

    public static function form(Schema $schema): Schema
    {
        $backup = static::KIND === Extra::BACKUP_PLAN;

        return $schema->columns(2)->components([
            // A storage class uses a custom-size disk offering; a backup plan a backup offering.
            FromCloud::section(fn (): InventoryKind => $backup ? InventoryKind::BackupOfferings : InventoryKind::DiskOfferings, function (InventoryItem $i, Set $set): bool {
                $set('name', $i->name);

                return false;
            }, $backup ? null : fn (InventoryItem $i): bool => ($i->details['Size'] ?? null) === 'custom'),
            TextInput::make('name')->required()->maxLength(100)->placeholder(static::EXAMPLES['name']),
            TextInput::make('code')->required()->maxLength(60)->regex('/^[a-z0-9][a-z0-9_.-]*$/')->unique(ignoreRecord: true)->visibleOn('create')->helperText('Never changes.'),
            TextInput::make('description')->label('Summary customers see')->maxLength(255)->columnSpanFull()->placeholder(static::EXAMPLES['summary']),
            TextInput::make('sort')->integer()->default(0)->helperText(static::EXAMPLES['sort']),
            Select::make('price')->columnSpanFull()->label('Hourly price (pay as you go), per GB')->searchable()->live()
                ->options(fn (): array => array_map(fn (array $o): string => $o['label'], SizeResource::priceOptions()))
                ->helperText('A usage price on the GB-hours meter, from CloudBill\'s default price book.'),
            Select::make('term_offering')->columnSpanFull()->label('Monthly / yearly price (fixed term), per GB')->options(fn (): array => SizeResource::termOfferings())->searchable()->nullable()->live()
                ->helperText('A separate offering from the hourly one, or CloudBill would charge both. Leave empty for hourly only.'),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (Get $get): bool => blank($get('price')) && blank($get('term_offering')))->helperText('Needs a CloudBill price.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->recordUrl(fn (Extra $record): string => static::getUrl('view', ['record' => $record]))->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Extra $e): ?string => $e->description),
            TextColumn::make('cloudbill_offering')->label('Hourly price')->placeholder('No price yet')->fontFamily('mono'),
            TextColumn::make('term_offering')->label('Fixed term')->placeholder('Hourly only')->fontFamily('mono'),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Extra $e) => $e->priceReference() === null && $e->term_offering === null),
            TextColumn::make('regions')->label('Regions')->badge()
                ->state(fn (Extra $e): string => ($n = ProductOffering::query()->where('product_type', static::PRODUCT_TYPE)->where('product_id', $e->id)->count()) === 0 ? 'Not available' : "{$n} region".($n === 1 ? '' : 's'))
                ->color(fn (string $state): string => $state === 'Not available' ? 'warning' : 'gray'),
        ])->toolbarActions([ProductBulkActions::group()])->recordActions([
            EditAction::make()->after(fn () => PublishCatalog::soon())
                ->mutateRecordDataUsing(fn (array $data, Extra $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => SizeResource::fromForm($data)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageStorageClasses::route('/'), 'view' => Pages\ViewStorageClass::route('/{record}')];
    }
}
