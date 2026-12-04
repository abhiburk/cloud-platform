<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use App\Filament\Support\CloudBillPrice;
use App\Filament\Support\PublishCatalog;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Modules\Catalog\Application\CatalogPublisher;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Services\Definitions;

/**
 * Cloud services (docs/ADMIN_PLAN.md §3a): every cloud feature the platform implements; the tenant offers it or not,
 * and for each billable unit chooses free or billed (at a price kept in Options and licences).
 */
class CloudServiceResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = CloudService::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquare3Stack3d;

    protected static string|\UnitEnum|null $navigationGroup = 'Services & pricing';

    protected static ?string $navigationLabel = 'Cloud services';

    protected static ?string $modelLabel = 'cloud service';

    protected static ?string $pluralModelLabel = 'Cloud services';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Everything customers can use in the cloud. Offer a service or not, and for each billable part choose free or a price. Machines and volumes are priced by their plans and storage classes.';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Toggle::make('is_enabled')->label('Offered to customers')
                ->helperText(fn (CloudService $record): ?string => $record->definition()->requires === [] ? null
                    : 'Needs '.implode(', ', array_map(static fn (string $k): string => Definitions::of($k)->label, $record->definition()->requires)).' offered too.'),
            TextInput::make('name')->label('Name customers see')->maxLength(100)->placeholder(fn (CloudService $record): string => $record->definition()->label),
            Textarea::make('description')->label('Description customers see')->maxLength(500)->rows(2)->placeholder(fn (CloudService $record): string => $record->definition()->description),
            Repeater::make('charges')->relationship()->label('Billing')->addable(false)->deletable(false)->reorderable(false)->columns(2)->columnSpanFull()
                ->visible(fn (CloudService $record): bool => $record->definition()->billing === 'units')
                ->helperText('Billed: pick what it is billed as, or + to make one (kept in Options and licences, so one can serve several services). Its price is set in CloudBill.')
                ->itemLabel(fn (array $state, CloudService $record): string => $record->definition()->units[$state['unit'] ?? ''] ?? (string) ($state['unit'] ?? ''))
                ->schema([
                    ToggleButtons::make('billing')->hiddenLabel()->inline()->live()->options(['free' => 'Free', 'billed' => 'Billed'])
                        ->colors(['free' => 'gray', 'billed' => 'success'])
                        ->afterStateHydrated(fn (ToggleButtons $component, Get $get) => $component->state($get('extra_id') === null ? 'free' : 'billed'))->dehydrated(false),
                    Select::make('extra_id')->label('Price')->columnSpanFull()->native(false)->searchable()
                        ->options(fn (): array => self::prices())
                        ->visible(fn (Get $get): bool => $get('billing') === 'billed')->required(fn (Get $get): bool => $get('billing') === 'billed')
                        ->dehydratedWhenHidden()->dehydrateStateUsing(fn (?string $state, Get $get): ?string => $get('billing') === 'billed' ? $state : null)
                        // A price made here: a "Cloud service price" item with a CloudBill price (kept in Options and licences).
                        ->createOptionForm([
                            TextInput::make('name')->label('Name')->required()->maxLength(100)->placeholder('Load balancer, per hour'),
                            Select::make('meter')->label('Measured as')->required()->native(false)
                                ->options(fn (): array => array_map(static fn (array $m): string => $m[0], CatalogPublisher::METERS))
                                ->helperText('It is published to CloudBill as an offering; set its price there (Offering prices).'),
                        ])
                        ->createOptionUsing(fn (array $data): string => self::newPrice($data))
                        ->createOptionModalHeading('New price'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)
            ->modifyQueryUsing(fn ($query) => $query->with('charges.extra'))
            ->defaultGroup(Group::make('category')->label('')->getKeyFromRecordUsing(fn (CloudService $r): string => $r->definition()->category)
                ->getTitleFromRecordUsing(fn (CloudService $r): string => Definitions::CATEGORIES[$r->definition()->category])->orderQueryUsing(fn ($query) => $query->orderBy('sort')))
            ->columns([
                TextColumn::make('label')->label('Service')->weight('semibold')->state(fn (CloudService $r): string => $r->label())
                    ->description(fn (CloudService $r): string => $r->description ?? $r->definition()->description)->wrap(),
                TextColumn::make('billing')->label('Billing')->badge()->state(fn (CloudService $r): string => self::billing($r))
                    ->color(fn (string $state): string => match (true) {
                        $state === 'Through plans' => 'info', str_starts_with($state, 'Free') => 'gray', default => 'success'
                    }),
                TextColumn::make('connections')->label('Provided by')->state(fn (CloudService $r): string => self::providedBy($r))->color('gray'),
                ToggleColumn::make('is_enabled')->label('Offered'),
            ])
            ->filters([SelectFilter::make('is_enabled')->label('Offered')->options(['1' => 'Offered', '0' => 'Not offered'])])
            ->recordActions([EditAction::make()->modalHeading(fn (CloudService $r): string => $r->definition()->label)]);
    }

    /** @return array<string, string> priced items (Options and licences) by id => "name · offering per unit" */
    private static function prices(): array
    {
        // Usage prices only (not add-ons, account or one-time services, or licences).
        return Extra::query()->whereIn('kind', [Extra::CLOUD_UNIT, Extra::PUBLIC_IPV4, 'snapshot', 'volume'])->orderBy('name')->get()
            ->filter(fn (Extra $e): bool => $e->priceReference()?->meter !== null)
            ->mapWithKeys(fn (Extra $e): array => [$e->id => $e->name.' · '.$e->offeringCode().' · '.CloudBillPrice::summary($e)])->all();
    }

    /** @param  array<string, mixed>  $data */
    private static function newPrice(array $data): string
    {
        $meter = (string) $data['meter'];
        if (! array_key_exists($meter, CatalogPublisher::METERS)) {
            throw new \InvalidArgumentException('Unknown meter.');
        }
        $extra = Extra::query()->create(['kind' => Extra::CLOUD_UNIT, 'code' => Str::slug((string) $data['name']).'-'.Str::lower(Str::random(4)), 'name' => (string) $data['name'],
            'is_enabled' => true, 'cloudbill_meter' => $meter]);
        PublishCatalog::soon();

        return (string) $extra->id;
    }

    public static function billing(CloudService $service): string
    {
        $d = $service->definition();
        if ($d->billing === 'plans') {
            return 'Through plans';
        }
        if ($d->billing === 'free') {
            return 'Free (nothing to bill)';
        }
        $billed = $service->charges->filter(fn (CloudServiceCharge $c): bool => ! $c->isFree());

        return match (true) {
            $billed->isEmpty() => 'Free',
            $billed->count() === $service->charges->count() => 'Billed',
            default => 'Partly billed',
        };
    }

    private static function providedBy(CloudService $service): string
    {
        $names = Connection::query()->whereJsonContains('services', $service->key)->orderBy('name')->pluck('name')->all();

        return $names === [] ? 'No connection yet' : implode(', ', $names);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCloudServices::route('/')];
    }
}
