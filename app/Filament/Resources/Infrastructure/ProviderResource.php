<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;

/** Cloud providers (docs/ADMIN_PLAN.md §3): the kinds of cloud this release has connectors for. Seeded, not created. */
class ProviderResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Provider::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    protected static string|\UnitEnum|null $navigationGroup = 'Infrastructure';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'The kinds of cloud the platform can work with. Enable one to create connections for it; each comes with its services, credentials and settings.';

    protected static ?string $navigationLabel = 'Providers';

    protected static ?int $navigationSort = 0;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('sort')->numeric()->default(0),
            Textarea::make('description')->maxLength(500)->rows(3)->columnSpanFull(),
            FileUpload::make('logo_path')->label('Logo')->image()->disk('public')->directory('provider-logos')->acceptedFileTypes(['image/png', 'image/svg+xml', 'image/webp'])->maxSize(256),
            Toggle::make('is_enabled')->label('Enabled: new connections can be created')
                ->disabled(fn (?Provider $record): bool => $record !== null && ! $record->definition()->hasConnector)
                ->helperText(fn (?Provider $record): ?string => $record !== null && ! $record->definition()->hasConnector ? 'Its connector is not in this release yet.' : null),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->columns([
            ImageColumn::make('logo_path')->label('')->disk('public')->size(32)->defaultImageUrl(null),
            TextColumn::make('name')->weight('semibold')->description(fn (Provider $record): ?string => $record->description)->wrap(),
            TextColumn::make('code')->fontFamily('mono'),
            TextColumn::make('services')->label('Services')->state(fn (Provider $record): string => (string) count($record->definition()->services))->alignEnd(),
            TextColumn::make('connections')->label('Connections')->alignEnd()->state(fn (Provider $record): int => Connection::query()->where('provider_id', $record->id)->count()),
            TextColumn::make('is_enabled')->label('Status')->badge()
                ->state(fn (Provider $record): string => ! $record->definition()->hasConnector ? 'Connector coming' : ($record->is_enabled ? 'Enabled' : 'Disabled'))
                ->color(fn (string $state): string => match ($state) {
                    'Enabled' => 'success', 'Connector coming' => 'warning', default => 'gray'
                }),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageProviders::route('/')];
    }
}
