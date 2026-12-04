<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\FromCloud;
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
use Modules\Catalog\Domain\VolumePlan;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;

/** Volume plans (docs/VOLUMES.md): fixed sizes of a storage class, each with a fixed-size disk offering per region. */
class VolumePlanResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = VolumePlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Volume sizes';

    /** Shown under Storage plans in the menu: fixed sizes of a storage plan. */
    protected static ?string $navigationParentItem = 'Storage plans';

    protected static ?string $modelLabel = 'volume size';

    protected static ?string $pluralModelLabel = 'Volume sizes';

    protected static ?int $navigationSort = 4;

    public const string DESCRIPTION = 'Ready-made sizes of a storage plan (SSD 50 GB…) customers can pick besides any size. Priced as their storage plan per GB. Open one to choose its fixed-size disk offering in each region.';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            // A fixed-size disk offering: its size (locked).
            FromCloud::section(fn (): InventoryKind => InventoryKind::DiskOfferings, function (InventoryItem $i, Set $set): bool {
                $gb = (int) (FromCloud::number($i->details['Size'] ?? null) ?? 0);
                $set('size_gb', $gb);
                $set('name', $i->name);

                return $gb > 0;
            }, fn (InventoryItem $i): bool => ($i->details['Size'] ?? null) !== 'custom'),
            Select::make('storage_class_id')->label('Storage plan')->required()->options(fn (): array => Extra::query()->where('kind', Extra::VOLUME)->orderBy('sort')->pluck('name', 'id')->all())
                ->disabledOn('edit')->helperText('Its price is the storage plan\'s, per GB.'),
            TextInput::make('size_gb')->label('Size (GB)')->required()->integer()->minValue(1)->maxValue(2000)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create')
                ->helperText('Never changes: volumes on the plan have it.'),
            TextInput::make('name')->required()->maxLength(100)->placeholder('SSD 50 GB'),
            TextInput::make('sort')->integer()->default(0)->helperText('Smaller first.'),
            Toggle::make('is_enabled')->label('Offered to customers')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->recordUrl(fn (VolumePlan $record): string => static::getUrl('view', ['record' => $record]))
            ->modifyQueryUsing(fn (Builder $query) => $query->with('storageClass'))->columns([
                TextColumn::make('name')->weight('semibold'),
                TextColumn::make('storageClass.name')->label('Storage plan'),
                TextColumn::make('size_gb')->label('Size')->formatStateUsing(fn (int $state): string => number_format($state).' GB')->alignEnd(),
                ToggleColumn::make('is_enabled')->label('Offered'),
                TextColumn::make('regions')->label('Regions')->badge()
                    ->state(fn (VolumePlan $p): string => ($n = ProductOffering::query()->where('product_type', ProductOffering::VOLUME_PLAN)->where('product_id', $p->id)->count()) === 0 ? 'Not available' : "{$n} region".($n === 1 ? '' : 's'))
                    ->color(fn (string $state): string => $state === 'Not available' ? 'warning' : 'gray'),
            ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageVolumePlans::route('/'), 'view' => Pages\ViewVolumePlan::route('/{record}')];
    }
}
