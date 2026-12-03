<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\OperatingSystem;

/** Operating systems (docs/ADMIN_PLAN.md S3c): what customers pick first, with its icon; versions are the images. */
class OperatingSystemResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = OperatingSystem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Operating systems';

    protected static ?int $navigationSort = 6;

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'What customers pick first on Create machine, with its icon. Its versions (Products → OS versions) each have their template per region.';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(60)->unique(ignoreRecord: true)->placeholder('Ubuntu'),
            Select::make('family')->options(['linux' => 'Linux', 'windows' => 'Windows', 'bsd' => 'BSD', 'other' => 'Other'])->required()->default('linux')->native(false),
            Select::make('icon')->label('Built-in icon')->options(OperatingSystem::ICONS)->nullable()->native(false)->placeholder('None'),
            TextInput::make('sort')->integer()->default(0)->helperText('Smaller first.'),
            // PNG or WebP only: an SVG on the public disk could carry script.
            FileUpload::make('icon_path')->label('Or upload an icon')->columnSpanFull()->image()->acceptedFileTypes(['image/png', 'image/webp'])->maxSize(512)
                ->disk('public')->directory('os-icons')->visibility('public')->helperText('Square PNG or WebP, at least 96 px. Used instead of the built-in icon.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->modifyQueryUsing(fn ($query) => $query->withCount(['versions', 'versions as offered_count' => fn ($q) => $q->where('is_enabled', true)]))->columns([
            ImageColumn::make('icon_url')->label('')->state(fn (OperatingSystem $os): ?string => $os->iconUrl())->imageSize(28),
            TextColumn::make('name')->weight('semibold')->searchable(),
            TextColumn::make('family')->badge()->formatStateUsing(fn (string $state): string => $state === 'bsd' ? 'BSD' : ucfirst($state)),
            TextColumn::make('versions_count')->label('Versions')->formatStateUsing(fn (int $state, OperatingSystem $os): string => $state === 0 ? 'None yet' : $os->getAttribute('offered_count')." of {$state} offered"),
        ])->recordUrl(fn (OperatingSystem $record): string => ImageResource::getUrl('index', ['tableSearch' => $record->name]))
            ->recordActions([EditAction::make(), DeleteAction::make()->visible(fn (OperatingSystem $os): bool => (int) $os->getAttribute('versions_count') === 0)]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageOperatingSystems::route('/')];
    }
}
