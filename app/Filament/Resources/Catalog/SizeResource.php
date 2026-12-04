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
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Throwable;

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
        return $schema->components([
            // From a compute offering: its vCPU, memory and disk (locked); a custom one leaves them to choose.
            FromCloud::section(fn (): InventoryKind => InventoryKind::ComputeOfferings, function (InventoryItem $i, Set $set): bool {
                $set('name', $i->name);
                $cpu = FromCloud::number($i->details['CPU'] ?? null);
                if ($cpu === null) {
                    return false;
                }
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
            TextInput::make('cpu')->label('vCPU')->required()->integer()->minValue(1)->maxValue(512)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('memory_mb')->label('Memory (MB)')->required()->integer()->minValue(256)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('disk_gb')->label('Boot disk (GB, 0: chosen by the customer)')->required()->integer()->minValue(0)->default(0)->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || FromCloud::locked($get))->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('included_traffic_gb')->label('Included outbound traffic per month (GB)')->integer()->minValue(0)->placeholder('None'),
            TextInput::make('sort')->numeric()->default(0)->helperText('Smaller first.'),
            Select::make('price')->columnSpanFull()->label('Hourly price (pay as you go)')->options(fn (): array => array_map(fn (array $o): string => $o['label'], self::priceOptions()))
                ->searchable()->live()->helperText('From CloudBill\'s default price book. Customers on another price book get their own price for the same offering.'),
            Select::make('term_offering')->columnSpanFull()->label('Monthly / yearly price (fixed term)')->options(fn (): array => self::termOfferings())->searchable()->nullable()
                ->helperText('A separate CloudBill offering whose recurring price has monthly and/or annual rates. Leave empty to sell this plan hourly only.'),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (Get $get): bool => blank($get('price')) && blank($get('term_offering')))
                ->helperText('Needs a CloudBill price.'),
        ]);
    }

    /** @return array<string, array{label: string, reference: PriceReference}> */
    public static function priceOptions(): array
    {
        try {
            return once(fn (): array => app(Prices::class)->options());
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    /** @return array<string, string> offerings with recurring prices (any of CloudBill's cycles) → label */
    public static function termOfferings(): array
    {
        $terms = [];
        foreach (self::priceOptions() as $option) {
            $r = $option['reference'];
            if ($r->chargeType === 'recurring' && $r->billingCycle !== null) {
                // one entry per offering: its name once, then each rate ("per month · INR 999 …")
                $terms[$r->offering] = isset($terms[$r->offering]) ? $terms[$r->offering].'  |  '.Str::after($option['label'], $r->offering.' · ') : $option['label'];
            }
        }
        ksort($terms);

        return $terms;
    }

    /**
     * The form's "price" choice ⇄ the size's CloudBill columns.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fromForm(array $data): array
    {
        $reference = isset($data['price']) ? (self::priceOptions()[$data['price']]['reference'] ?? null) : null;
        unset($data['price']);
        $data = [...$data, 'cloudbill_offering' => $reference?->offering, 'cloudbill_charge_type' => $reference?->chargeType,
            'cloudbill_meter' => $reference?->meter, 'cloudbill_billing_cycle' => $reference?->billingCycle, 'price_unit' => $reference?->unit];
        if ($reference === null && blank($data['term_offering'] ?? null)) {
            $data['is_enabled'] = false;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->modifyQueryUsing(fn ($query) => $query->with('tier.category'))
            ->recordUrl(fn (Size $record): string => static::getUrl('view', ['record' => $record]))
            ->defaultGroup(Group::make('tier_id')->label('')->getTitleFromRecordUsing(fn (Size $s): string => $s->tier?->label() ?? 'No tier'))
            ->columns([
                TextColumn::make('name')->weight('semibold')->description(fn (Size $s) => $s->code),
                TextColumn::make('cpu')->label('vCPU'),
                TextColumn::make('memory_mb')->label('Memory')->formatStateUsing(fn (int $state) => rtrim(rtrim(number_format($state / 1024, 1), '0'), '.').' GB'),
                TextColumn::make('disk_gb')->label('Disk')->suffix(' GB'),
                TextColumn::make('cloudbill_offering')->label('CloudBill price')->placeholder('No price yet')->fontFamily('mono')
                    ->description(fn (Size $s) => $s->price_unit === null ? null : 'per '.$s->price_unit),
                TextColumn::make('term_offering')->label('Fixed term')->placeholder('Hourly only')->fontFamily('mono'),
                ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Size $s) => $s->missing_at !== null || ($s->priceReference() === null && $s->term_offering === null)),
                TextColumn::make('regions')->label('Regions')->badge()
                    ->state(fn (Size $s): string => ($n = ProductOffering::query()->where('product_type', ProductOffering::PLAN)->where('product_id', $s->id)->count()) === 0 ? 'Not available' : "{$n} region".($n === 1 ? '' : 's'))
                    ->color(fn (string $state): string => $state === 'Not available' ? 'warning' : 'gray'),
            ])->toolbarActions([ProductBulkActions::group()])->recordActions([
                EditAction::make()->after(fn () => PublishCatalog::soon())
                    ->mutateRecordDataUsing(fn (array $data, Size $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                    ->mutateDataUsing(fn (array $data): array => self::fromForm($data)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSizes::route('/'), 'view' => Pages\ViewSize::route('/{record}')];
    }
}
