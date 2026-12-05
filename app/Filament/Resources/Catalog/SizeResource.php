<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\CloudBillPrice;
use App\Filament\Support\FromCloud;
use App\Filament\Support\ProductBulkActions;
use App\Filament\Support\PublishCatalog;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;

/**
 * Machine sizes and the CloudBill price each is sold at. A size can be offered only once it has a price; customers see
 * CloudBill's quote for their own account (price book, currency), never a number stored here.
 */
class SizeResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Size::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static ?string $navigationLabel = 'Compute plans';

    protected static ?string $modelLabel = 'plan';

    protected static ?string $pluralModelLabel = 'Compute plans';

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Machine plans customers choose from, by category and tier, with their CloudBill price. Open a plan to choose the compute offering it uses in each region.';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        $custom = fn (?Size $record, Get $get): bool => (bool) ($record->is_custom ?? $get('is_custom'));

        return $schema->components([
            // From a compute offering: its vCPU, memory and disk (locked); a custom one makes a custom plan.
            FromCloud::section(fn (): InventoryKind => InventoryKind::ComputeOfferings, function (InventoryItem $i, Set $set): bool {
                $set('name', $i->name);
                $cpu = FromCloud::number($i->details['CPU'] ?? null);
                if ($cpu === null) {   // a custom offering: a custom plan
                    $set('is_custom', true);

                    return false;
                }
                $set('is_custom', false);
                $set('cpu', (int) $cpu);
                $set('memory_mb', (int) round((FromCloud::number($i->details['Memory'] ?? null) ?? 0) * 1024));
                $set('disk_gb', (int) (FromCloud::number($i->details['Root disk'] ?? null) ?? 0));

                return true;
            }),
            Select::make('tier_id')->label('Category › tier')->required()->native(false)->searchable()
                ->options(fn (): array => PlanTier::query()->with('category')->get()->sortBy(fn (PlanTier $t): string => sprintf('%05d%05d', $t->category->sort, $t->sort))
                    ->groupBy(fn (PlanTier $t): string => $t->category->name)->map(fn ($tiers) => $tiers->mapWithKeys(fn (PlanTier $t): array => [$t->id => $t->label()])->all())->all())
                ->helperText('Manage categories and tiers in Products → Compute plans → Plan categories.'),
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('code')->required()->maxLength(60)->regex('/^[a-z0-9][a-z0-9_.-]*$/')->unique(ignoreRecord: true)->visibleOn('create')->helperText('Never changes.'),
            Toggle::make('is_custom')->label('Custom: customers choose vCPU and memory')->live()->visibleOn('create')->columnSpanFull()
                ->helperText('Billed per vCPU and per GB of memory (two prices in CloudBill). It runs on a CloudStack custom compute offering.'),
            Fieldset::make('Limits')->columns(2)->columnSpanFull()->visible($custom)->schema([
                TextInput::make('min_cpu')->label('Smallest vCPU')->integer()->minValue(1)->maxValue(512)->default(1)->required($custom),
                TextInput::make('max_cpu')->label('Largest vCPU')->integer()->minValue(1)->maxValue(512)->default(16)->required($custom)->gte('min_cpu'),
                TextInput::make('min_memory_gb')->label('Least memory (GB)')->integer()->minValue(1)->maxValue(4096)->default(1)->required($custom),
                TextInput::make('max_memory_gb')->label('Most memory (GB)')->integer()->minValue(1)->maxValue(4096)->default(64)->required($custom)->gte('min_memory_gb'),
                TextInput::make('min_memory_per_cpu_gb')->label('Least memory per vCPU (GB)')->integer()->minValue(1)->maxValue(64)->default(1)->required($custom),
                TextInput::make('max_memory_per_cpu_gb')->label('Most memory per vCPU (GB)')->integer()->minValue(1)->maxValue(64)->default(8)->required($custom)->gte('min_memory_per_cpu_gb'),
            ]),
            TextInput::make('cpu')->label('vCPU')->required()->integer()->minValue(1)->maxValue(512)->hidden($custom)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('memory_mb')->label('Memory (MB)')->required()->integer()->minValue(256)->hidden($custom)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('disk_gb')->label('Boot disk (GB, 0: chosen by the customer)')->required()->integer()->minValue(0)->default(0)->hidden($custom)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('included_traffic_gb')->label('Included outbound traffic per month (GB)')->integer()->minValue(0)->placeholder('None'),
            TextInput::make('sort')->numeric()->default(0)->helperText('Smaller first.'),
            CloudBillPrice::entry()->columnSpanFull(),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (?Model $record): bool => $record === null || ! CloudBillPrice::priced($record))->helperText('Needs a price in CloudBill.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->modifyQueryUsing(fn ($query) => $query->with('tier.category'))
            ->recordUrl(fn (Size $record): string => static::getUrl('view', ['record' => $record]))
            ->defaultGroup(Group::make('tier_id')->label('')->getTitleFromRecordUsing(fn (Size $s): string => $s->tier?->label() ?? 'No tier'))
            ->columns([
                TextColumn::make('name')->weight('semibold')->description(fn (Size $s) => $s->code),
                TextColumn::make('cpu')->label('vCPU')->formatStateUsing(fn (int $state, Size $s): string => $s->is_custom ? "{$s->min_cpu}–{$s->max_cpu}" : (string) $state),
                TextColumn::make('memory_mb')->label('Memory')->formatStateUsing(fn (int $state, Size $s): string => $s->is_custom ? "{$s->min_memory_gb}–{$s->max_memory_gb} GB" : rtrim(rtrim(number_format($state / 1024, 1), '0'), '.').' GB'),
                TextColumn::make('disk_gb')->label('Disk')->formatStateUsing(fn (int $state, Size $s): string => $s->is_custom ? 'Chosen' : "{$state} GB"),
                CloudBillPrice::column(),
                ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Size $s) => $s->missing_at !== null || ! CloudBillPrice::priced($s)),
                TextColumn::make('regions')->label('Regions')->badge()
                    ->state(fn (Size $s): string => ($n = ProductOffering::query()->where('product_type', ProductOffering::PLAN)->where('product_id', $s->id)->count()) === 0 ? 'Not available' : "{$n} region".($n === 1 ? '' : 's'))
                    ->color(fn (string $state): string => $state === 'Not available' ? 'warning' : 'gray'),
            ])->toolbarActions([ProductBulkActions::group()])->recordActions([
                EditAction::make()->after(fn () => PublishCatalog::soon())->mutateDataUsing(fn (array $data, Size $record): array => self::withMinimums($data, $record)),
            ]);
    }

    /**
     * A custom plan's own vCPU and memory are its smallest machine (its limits' minimums); a fixed plan's data as given.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withMinimums(array $data, ?Size $record = null): array
    {
        if (! (bool) ($record->is_custom ?? $data['is_custom'] ?? false)) {
            return $data;
        }
        $cpu = (int) ($data['min_cpu'] ?? $record->min_cpu ?? 1);
        $memory = max((int) ($data['min_memory_gb'] ?? $record->min_memory_gb ?? 1), $cpu * (int) ($data['min_memory_per_cpu_gb'] ?? $record->min_memory_per_cpu_gb ?? 1));

        return [...$data, 'cpu' => $cpu, 'memory_mb' => $memory * 1024, 'disk_gb' => 0];
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSizes::route('/'), 'view' => Pages\ViewSize::route('/{record}')];
    }
}
