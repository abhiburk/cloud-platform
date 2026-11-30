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
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Catalog\Domain\Size;
use Throwable;

/**
 * Machine sizes and the CloudBill price each is sold at. A size can be offered only once it has a price; customers see
 * CloudBill's quote for their own account (price book, currency), never a number stored here.
 */
class SizeResource extends Resource
{
    protected static ?string $model = Size::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalog';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('sort')->numeric()->default(0)->helperText('Smaller first.'),
            Select::make('price')->label('CloudBill price')->options(fn (): array => array_map(fn (array $o): string => $o['label'], self::priceOptions()))
                ->searchable()->live()->helperText('From CloudBill\'s default price book. Customers on another price book get their own price for the same offering.'),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (Get $get): bool => blank($get('price')))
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
        if ($reference === null) {
            $data['is_enabled'] = false;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Size $s) => $s->code),
            TextColumn::make('cpu')->label('vCPU'),
            TextColumn::make('memory_mb')->label('Memory')->formatStateUsing(fn (int $state) => rtrim(rtrim(number_format($state / 1024, 1), '0'), '.').' GB'),
            TextColumn::make('disk_gb')->label('Disk')->suffix(' GB'),
            TextColumn::make('cloudbill_offering')->label('CloudBill price')->placeholder('No price yet')->fontFamily('mono')
                ->description(fn (Size $s) => $s->price_unit === null ? null : 'per '.$s->price_unit),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Size $s) => $s->missing_at !== null || $s->priceReference() === null),
            TextColumn::make('missing_at')->label('Provider')->badge()->state(fn (Size $s) => $s->missing_at === null ? 'Available' : 'Gone')
                ->color(fn (string $state) => $state === 'Gone' ? 'danger' : 'gray'),
        ])->recordActions([
            EditAction::make()
                ->mutateRecordDataUsing(fn (array $data, Size $record): array => [...$data, 'price' => $record->priceReference()?->key()])
                ->mutateDataUsing(fn (array $data): array => self::fromForm($data)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSizes::route('/')];
    }
}
