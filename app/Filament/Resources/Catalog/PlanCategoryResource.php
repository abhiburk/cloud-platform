<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\PlanCategory;
use Modules\Catalog\Domain\Size;

/** Plan categories and their tiers (docs/ADMIN_PLAN.md S3a): what customers pick first on Create machine. */
class PlanCategoryResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = PlanCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Plan categories';

    protected static ?string $modelLabel = 'plan category';

    protected static ?string $pluralModelLabel = 'Plan categories';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'How compute plans are grouped for customers: a category (General purpose, CPU-optimised…) with its tiers (Regular, Premium AMD…).';

    protected static ?int $navigationSort = 2;

    /** Shown under Compute plans in the menu. */
    protected static ?string $navigationParentItem = 'Compute plans';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(100)->unique(ignoreRecord: true)->placeholder('General purpose'),
            TextInput::make('sort')->numeric()->default(0)->helperText('Smaller first.'),
            Textarea::make('description')->label('Description customers see')->maxLength(500)->rows(2)->columnSpanFull(),
            Repeater::make('tiers')->relationship()->label('Tiers')->columnSpanFull()->columns(3)->orderColumn('sort')->minItems(1)->defaultItems(1)
                ->addActionLabel('Add a tier')->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                ->schema([
                    TextInput::make('name')->required()->maxLength(100)->placeholder('Regular'),
                    TextInput::make('description')->maxLength(500)->columnSpan(2)->placeholder('e.g. Latest AMD EPYC'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->modifyQueryUsing(fn ($query) => $query->with('tiers'))->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (PlanCategory $c): ?string => $c->description),
            TextColumn::make('tiers')->label('Tiers')->state(fn (PlanCategory $c): string => $c->tiers->pluck('name')->join(' · ')),
            TextColumn::make('plans')->label('Plans')->alignEnd()->state(fn (PlanCategory $c): int => Size::query()->whereIn('tier_id', $c->tiers->pluck('id'))->count()),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make()->visible(fn (PlanCategory $c): bool => ! Size::query()->whereIn('tier_id', $c->tiers->pluck('id'))->exists()),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePlanCategories::route('/')];
    }
}
