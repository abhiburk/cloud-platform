<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog;

use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\ProductOffering;

/** Operating system images per region. Customers see an image by its name, in every region it is enabled in. */
class ImageResource extends Resource
{
    protected static ?string $model = Image::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalog';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Operating systems customers install, by OS family › OS › version, with sign-in details. Open an image to choose the template it uses in each region.';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100)->unique(ignoreRecord: true)->placeholder('Ubuntu 24.04 LTS'),
            Select::make('os_family')->label('OS family')->options(['linux' => 'Linux', 'windows' => 'Windows', 'bsd' => 'BSD', 'other' => 'Other'])->required()->default('linux')->native(false),
            TextInput::make('os_name')->label('OS')->required()->maxLength(60)->placeholder('Ubuntu')->helperText('Customers pick the OS, then its version.'),
            TextInput::make('os_version')->label('Version')->maxLength(60)->placeholder('24.04 LTS'),
            TextInput::make('min_disk_gb')->label('Minimum disk (GB)')->required()->integer()->minValue(1)->default(10),
            TextInput::make('sort')->numeric()->default(0),
            // PNG or WebP only: an SVG on the public disk could carry script.
            FileUpload::make('icon_path')->label('Icon')->image()->acceptedFileTypes(['image/png', 'image/webp'])->maxSize(512)
                ->disk('public')->directory('image-icons')->visibility('public')
                ->helperText('Square PNG or WebP, at least 96 px. Without one, customers see a generic icon for its OS.'),
            Select::make('licence_extra_id')->label('Licence')->options(fn (): array => Extra::query()->where('kind', 'licence')->pluck('name', 'id')->all())->nullable()
                ->helperText('Billed with every machine from this image, following its billing (e.g. Windows Server).'),
            Toggle::make('is_enabled')->label('Offered to customers'),
            // What the template supports. Empty: the default for its OS family (Windows: RDP 3389, Administrator, password; others: SSH 22, root, key pair).
            Section::make('Template')->columns(2)->columnSpanFull()
                ->description('What this template supports, so customers are asked for the right things. Leave a field empty for the default of its OS family.')
                ->schema([
                    TextInput::make('default_username')->label('Default username')->maxLength(32)->regex('/^[A-Za-z_][A-Za-z0-9_.-]*$/')
                        ->placeholder(fn (?Image $record): string => $record?->windows() ? 'Administrator' : 'root'),
                    Select::make('login_protocol')->label('Sign in with')->options(['ssh' => 'SSH', 'rdp' => 'Remote Desktop (RDP)'])
                        ->placeholder(fn (?Image $record): string => 'Default: '.($record?->windows() ? 'RDP' : 'SSH')),
                    TextInput::make('login_port')->label('Port')->integer()->minValue(1)->maxValue(65535)
                        ->placeholder(fn (?Image $record): string => $record?->windows() ? '3389' : '22'),
                    Select::make('password_enabled')->label('Password set at creation')->options([1 => 'Yes: set one and show it once', 0 => 'No'])
                        ->placeholder(fn (?Image $record): string => 'Default: '.($record?->windows() ? 'yes' : 'no'))
                        ->helperText('The template must accept a password from the cloud (CloudStack "password enabled").'),
                    Select::make('password_reset')->label('Password can be reset')->options([1 => 'Yes', 0 => 'No'])
                        ->placeholder('Default: as "Password set at creation"'),
                    Select::make('ssh_key_method')->label('SSH key')->options(['provider' => 'The cloud\'s key pair (CloudStack "SSH key enabled")',
                        'user_data' => 'Through the startup script (cloud-init)', 'none' => 'Not supported (password only)'])
                        ->placeholder(fn (?Image $record): string => 'Default: '.($record?->windows() ? 'not supported' : 'the cloud\'s key pair')),
                    Select::make('user_data_supported')->label('Runs a startup script')->options([1 => 'Yes (cloud-init or cloudbase-init)', 0 => 'No'])
                        ->placeholder('Default: yes')->helperText('Needed for marketplace apps and for SSH keys through the startup script.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->paginated(false)->recordUrl(fn (Image $record): string => static::getUrl('view', ['record' => $record]))
            ->defaultGroup(Group::make('os_name')->label('')->getTitleFromRecordUsing(fn (Image $i): string => ucfirst($i->os_family).' › '.($i->os_name ?? $i->name)))->columns([
                ImageColumn::make('icon_path')->label('')->disk('public')->square()->imageSize(28),
                TextColumn::make('name')->weight('semibold')->searchable()->description(fn (Image $i): ?string => $i->os_version),
                TextColumn::make('licence.name')->label('Licence')->placeholder('—'),
                TextColumn::make('min_disk_gb')->label('Min disk')->suffix(' GB'),
                ToggleColumn::make('is_enabled')->label('Offered'),
                TextColumn::make('regions')->label('Regions')->badge()
                    ->state(fn (Image $i): string => ($n = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('product_id', $i->id)->count()) === 0 ? 'Not available' : "{$n} region".($n === 1 ? '' : 's'))
                    ->color(fn (string $state): string => $state === 'Not available' ? 'warning' : 'gray'),
            ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageImages::route('/'), 'view' => Pages\ViewImage::route('/{record}')];
    }
}
