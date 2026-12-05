<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\CloudBillPrice;
use App\Filament\Support\PublishCatalog;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Application\CatalogPublisher;
use Modules\Catalog\Domain\Extra;

/** Options billed on their own next to a machine (public IPv4, licences, machine add-ons). Offered only with a CloudBill price, like sizes. */
class ExtraResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Extra::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|\UnitEnum|null $navigationGroup = 'Services & pricing';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Options and licences sold with machines or on their own: add-ons, account services and one-time services, each with its CloudBill price.';

    protected static ?string $navigationLabel = 'Options and licences';

    protected static ?int $navigationSort = 2;

    /** Staff create add-ons (docs/ADDONS.md); the other options come with the platform. */
    /** Storage classes and backup plans have their own pages. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNotIn('kind', [Extra::VOLUME, Extra::BACKUP_PLAN]);
    }

    public static function canCreate(): bool
    {
        return true;
    }

    public static function form(Schema $schema): Schema
    {
        // What staff create: a machine add-on or an account service (docs/ADDONS.md); the other options come with the platform.
        $kind = fn (?Extra $record, Get $get): ?string => $record->kind ?? $get('kind');
        $sold = fn (?Extra $record, Get $get): bool => in_array($kind($record, $get), [Extra::ADDON, Extra::SERVICE, Extra::ONE_TIME], true);
        $once = fn (?Extra $record, Get $get): bool => $kind($record, $get) === Extra::ONE_TIME;
        $addon = fn (?Extra $record, Get $get): bool => $kind($record, $get) === Extra::ADDON;
        $service = fn (?Extra $record, Get $get): bool => $kind($record, $get) === Extra::SERVICE;

        return $schema->components([
            Select::make('kind')->options([Extra::ADDON => 'Machine add-on (sold per machine)', Extra::SERVICE => 'Account service (sold to the organization, monthly or yearly)',
                Extra::ONE_TIME => 'One-time service (a setup, a migration, hours of help)',
                Extra::CLOUD_UNIT => 'Cloud service price (e.g. load balancer per hour, backup per GB), used in Cloud services'])
                ->default(Extra::ADDON)->required()->live()->native(false)->visibleOn('create'),
            TextInput::make('code')->required()->maxLength(60)->regex('/^[a-z0-9][a-z0-9_.-]*$/')->unique(ignoreRecord: true)
                ->helperText('Lowercase letters, numbers, dots, dashes and underscores; it never changes.')->visibleOn('create'),
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('description')->label('Summary')->maxLength(255),
            Textarea::make('details')->label('Details')->rows(4)->maxLength(5000)->visible($sold)->columnSpanFull()->helperText('What it includes and how it is delivered; shown in the marketplace.'),
            Select::make('os_family')->label('Only for')->options(['linux' => 'Linux machines', 'windows' => 'Windows machines'])->placeholder('Any machine')->nullable()->native(false)->visible($addon),
            TextInput::make('service_group')->label('Group')->maxLength(40)->visible($service)
                ->helperText('Services in one group replace each other, e.g. "support" for support plans. Leave empty otherwise.'),
            TextInput::make('sort')->integer()->default(0)->visible($sold),
            // Delivery and "Priced per" share a row.
            Select::make('delivery')->options(['automatic' => 'Works as soon as it is added', 'staff' => 'Staff set it up first (billed from then)'])->default('automatic')->required()->native(false)->visible($sold),
            Select::make('quantity_basis')->label('Priced per')->default('machine')->visible(fn (?Extra $record, Get $get): bool => ! $service($record, $get) && ! $once($record, $get))->options(['machine' => 'Machine', 'vcpu' => 'vCPU (quantity = the machine\'s vCPUs)', 'gb' => 'GB (quantity = the volume\'s or the boot disk\'s size)'])->required()->native(false),
            Select::make('cloudbill_meter')->label('Measured as')->visible(fn (?Extra $record, Get $get): bool => $kind($record, $get) === Extra::CLOUD_UNIT)->required()->native(false)
                ->options(fn (): array => array_map(static fn (array $m): string => $m[0], CatalogPublisher::METERS))->helperText('What the platform reports for it; CloudBill prices it per this unit.'),
            CloudBillPrice::entry()->columnSpanFull(),
            Toggle::make('is_enabled')->label('Offered to customers')->disabled(fn (?Model $record): bool => $record === null || ! CloudBillPrice::priced($record))->helperText('Needs a price in CloudBill.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (Extra $e) => $e->description),
            TextColumn::make('kind')->badge()->formatStateUsing(fn (string $state): string => ['licence' => 'Licence', 'volume' => 'Block storage', 'snapshot' => 'Snapshots', 'addon' => 'Add-on', 'service' => 'Account service', 'one_time' => 'One-time service', 'cloud_unit' => 'Cloud service price', 'image_storage' => 'Template and ISO storage'][$state] ?? 'Public IPv4'),
            TextColumn::make('quantity_basis')->label('Per')->formatStateUsing(fn (string $state): string => ['vcpu' => 'vCPU', 'gb' => 'GB'][$state] ?? 'machine'),
            CloudBillPrice::column(),
            ToggleColumn::make('is_enabled')->label('Offered')->disabled(fn (Extra $e) => ! CloudBillPrice::priced($e)),
        ])->recordActions([
            EditAction::make()->after(fn () => PublishCatalog::soon()),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageExtras::route('/')];
    }
}
