<?php

declare(strict_types=1);

namespace App\Filament\Resources\Marketplace;

use App\Filament\Concerns\GatedByRole;
use App\Models\Staff;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Marketplace\Application\Apps;
use Modules\Marketplace\Domain\App;

/**
 * Marketplace apps (docs/MARKETPLACE.md): ready machines made of a catalogue image plus a startup script run on first
 * boot. Saving a changed script makes a new version; machines keep the version they got.
 */
class AppResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = App::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = 'Products';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Apps customers can install on a new machine, with the ports they open and what they cost.';

    protected static ?string $navigationLabel = 'Marketplace apps';

    protected static ?int $navigationSort = 8;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Section::make('What customers see')->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')->required()->maxLength(80)->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, $set, ?App $record) => $record === null ? $set('slug', str((string) $state)->slug()->limit(60, '')->toString()) : null),
                TextInput::make('slug')->required()->maxLength(60)->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')->unique(ignoreRecord: true)->helperText('In the app\'s address: /marketplace/<slug>.'),
                TextInput::make('summary')->required()->maxLength(160)->columnSpanFull()->helperText('One line on the app card.'),
                Textarea::make('description')->rows(5)->maxLength(5000)->columnSpanFull(),
                Select::make('category')->options(App::CATEGORIES)->required(),
                FileUpload::make('logo_path')->label('Logo')->image()->acceptedFileTypes(['image/png', 'image/webp'])->maxSize(512)
                    ->disk('public')->directory('app-logos')->visibility('public')->helperText('Square PNG or WebP, at least 96 px.'),
                TextInput::make('sort')->integer()->default(0),
                Toggle::make('is_enabled')->label('Offered to customers'),
            ]),
            Section::make('Runs on')->columns(2)->columnSpanFull()->description('Templates it can be installed on, and the smallest machine it needs.')->schema([
                CheckboxList::make('images')->label('Images')->columnSpanFull()->columns(2)->required()
                    ->options(fn (): array => Image::query()->public()->whereNull('missing_at')->orderBy('name')->pluck('name', 'name')->all())
                    ->helperText('Images that run a startup script (cloud-init). The same name in several regions counts once.'),
                TextInput::make('min_vcpus')->label('Minimum vCPUs')->integer()->minValue(1)->maxValue(512),
                TextInput::make('min_memory_mb')->label('Minimum memory (MB)')->integer()->minValue(256)->maxValue(4194304),
                TextInput::make('min_disk_gb')->label('Minimum boot disk (GB)')->integer()->minValue(1)->maxValue(16384),
                Toggle::make('needs_public_ip')->label('Needs a public IPv4 address'),
                Select::make('addon_extra_id')->label('Suggested add-on')->nullable()->searchable()
                    ->options(fn (): array => Extra::query()->where('kind', Extra::ADDON)->orderBy('name')->pluck('name', 'id')->all())
                    ->helperText('A paid add-on chosen with the app on the create page (its licence, say); customers can drop it.'),
            ]),
            Section::make('Startup script')->columnSpanFull()->schema([
                Textarea::make('script')->label('Script (user data)')->required()->rows(16)->extraAttributes(['class' => 'font-mono'])
                    ->helperText('Runs once as root on first boot. Start with #cloud-config or #!/bin/bash (or #ps1_sysnative / <powershell> on Windows). At most 16 KB. '
                        .'Placeholders: {{machine_name}}, {{hostname}}, {{username}}, {{organization}}. Saving a change makes a new version; machines keep the one they got.')
                    ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (is_string($value) && ($problem = Apps::scriptProblem(str_replace("\r\n", "\n", $value))) !== null) {
                            $fail($problem);
                        }
                    }]),
            ]),
            Section::make('After install')->columns(2)->columnSpanFull()->schema([
                TextInput::make('install_minutes')->label('Takes about (minutes)')->integer()->minValue(1)->maxValue(240)
                    ->helperText('Customers see "Installing" for this long after the machine starts.'),
                Repeater::make('ports')->label('Ports it opens')->columns(3)->defaultItems(0)->addActionLabel('Add a port')->schema([
                    TextInput::make('port')->integer()->minValue(1)->maxValue(65535)->required(),
                    Select::make('protocol')->options(['tcp' => 'TCP', 'udp' => 'UDP'])->default('tcp')->required(),
                    TextInput::make('purpose')->maxLength(60)->required()->placeholder('WHM'),
                ]),
                Textarea::make('after_install')->label('Notes on the machine page')->rows(5)->maxLength(3000)->columnSpanFull()
                    ->helperText('E.g. "Open WHM at https://{{public_ip}}:2087 and sign in as {{username}}. Enter your cPanel licence there." Placeholders: {{public_ip}}, {{username}}, {{machine_name}}.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->columns([
            TextColumn::make('name')->weight('semibold')->description(fn (App $a): string => $a->summary),
            TextColumn::make('category')->formatStateUsing(fn (string $state): string => App::CATEGORIES[$state] ?? $state),
            TextColumn::make('images')->label('Images')->state(fn (App $a): string => implode(', ', $a->imageNames()))->wrap(),
            TextColumn::make('version')->label('Script')->state(fn (App $a): string => ($v = $a->latestVersion()) === null ? '—' : "v{$v->version}"),
            TextColumn::make('machines')->label('Machines')->state(fn (App $a): int => DB::table('machines')->where('marketplace_app_id', $a->id)->whereNotIn('status', ['destroyed', 'failed'])->count()),
            IconColumn::make('needs_public_ip')->label('Public IP')->boolean(),
            ToggleColumn::make('is_enabled')->label('Offered'),
        ])->recordActions([EditAction::make()->modalWidth('5xl')
            ->mutateRecordDataUsing(fn (array $data, App $record): array => [...$data, 'script' => $record->latestVersion()->script ?? '', 'images' => $record->imageNames()])
            ->using(fn (App $record, array $data): App => self::save($record, $data))]);
    }

    /**
     * Saves an app from its form: its columns, then its images and install script through Apps (a new script is a new
     * version, kept for machines already created).
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(App $app, array $data): App
    {
        $script = (string) ($data['script'] ?? '');
        $images = array_values(array_map('strval', (array) ($data['images'] ?? [])));
        unset($data['script'], $data['images']);
        $app->fill($data)->save();
        $apps = app(Apps::class);
        $apps->setImages($app, $images);
        $staff = auth('staff')->user();
        $apps->saveScript($app, $script, $staff instanceof Staff ? $staff->name : 'staff');

        return $app;
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListApps::route('/')];
    }
}
