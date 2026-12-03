<?php

declare(strict_types=1);

namespace App\Filament\Resources\Quotas;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Modules\Quotas\Domain\QuotaTier;

/**
 * Quota tiers: sets of limits organizations are given (docs/QUOTAS.md). One is where new organizations start; a tier
 * can move its organizations up once their billing is ready. Organizations can also get their own overrides.
 */
class QuotaTierResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = QuotaTier::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsVertical;

    protected static string|\UnitEnum|null $navigationGroup = 'Customers';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Default limits by tier. Every organization has a tier; its own limits can replace the tier\'s on its page.';

    protected static ?string $navigationLabel = 'Quota tiers';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(80),
            TextInput::make('code')->required()->maxLength(40)->alphaDash()->unique(ignoreRecord: true)->helperText('Stable id, e.g. "starter".'),
            Textarea::make('description')->maxLength(300)->columnSpanFull(),
            Toggle::make('is_default')->label('New organizations start on this tier'),
            Select::make('upgrades_to_id')->label('Once billing is ready, move to')->placeholder('Stay on this tier')
                ->options(fn (?QuotaTier $record): array => QuotaTier::query()->when($record !== null, fn ($q) => $q->whereKeyNot($record?->id))->orderBy('sort')->pluck('name', 'id')->all()),
            TextInput::make('sort')->integer()->default(0),
            Repeater::make('limits')->relationship()->columnSpanFull()->columns(3)->defaultItems(0)->addActionLabel('Add a limit')
                ->helperText('Leave the region empty for all regions together; add a row with a region for that region alone. A resource without a row has no limit.')
                ->schema([
                    Select::make('resource')->options(QuotaOptions::resources())->required()->searchable(),
                    Select::make('region_id')->label('Region')->options(QuotaOptions::regions())->placeholder('All regions'),
                    TextInput::make('limit')->integer()->minValue(0)->maxValue(10000000)->required(),
                ])
                ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    $keys = array_map(fn (array $row): string => ($row['resource'] ?? '').'|'.($row['region_id'] ?? ''), is_array($value) ? array_values($value) : []);
                    if (count($keys) !== count(array_unique($keys))) {
                        $fail('Each resource can be listed once per region.');
                    }
                }]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (QuotaTier $t): ?string => $t->description),
            TextColumn::make('code')->fontFamily('mono'),
            IconColumn::make('is_default')->label('New organizations')->boolean(),
            TextColumn::make('upgradesTo.name')->label('Moves up to')->placeholder('—'),
            TextColumn::make('limits_count')->counts('limits')->label('Limits'),
            TextColumn::make('organizations')->label('Organizations')
                ->state(fn (QuotaTier $t): int => DB::table('organization_quota_tiers')->where('quota_tier_id', $t->id)->count()),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageQuotaTiers::route('/')];
    }
}
