<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\VolumePlan;

/** Volume plans (docs/VOLUMES.md): fixed sizes of a storage class, each with a fixed-size disk offering per region. */
class VolumePlanResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = VolumePlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Volume plans';

    protected static ?string $modelLabel = 'volume plan';

    protected static ?int $navigationSort = 4;

    public const string DESCRIPTION = 'Fixed volume sizes customers can pick (besides a custom size), per storage class. Priced as their class per GB. Open a plan to choose its fixed-size disk offering in each region.';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('storage_class_id')->label('Storage class')->required()->options(fn (): array => Extra::query()->where('kind', Extra::VOLUME)->orderBy('sort')->pluck('name', 'id')->all())
                ->disabledOn('edit')->helperText('Prices come from the class (per GB).'),
            TextInput::make('size_gb')->label('Size (GB)')->required()->integer()->minValue(1)->maxValue(2000)->disabledOn('edit')->helperText('Never changes: volumes on the plan have it.'),
            TextInput::make('name')->required()->maxLength(100)->placeholder('SSD 50 GB'),
            TextInput::make('sort')->integer()->default(0)->helperText('Smaller first.'),
            Toggle::make('is_enabled')->label('Offered to customers')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->recordUrl(fn (VolumePlan $record): string => static::getUrl('view', ['record' => $record]))
            ->modifyQueryUsing(fn ($q) => $q->with('storageClass'))->columns([
                TextColumn::make('name')->weight('semibold'),
                TextColumn::make('storageClass.name')->label('Storage class'),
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
