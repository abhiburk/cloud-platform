<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure;

use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Domain\Cloud;
use Modules\Infrastructure\Domain\CloudType;

/** Cloud connections (docs/ADMIN_PLAN.md §3): where regions run. Credentials are encrypted and never shown again. */
class CloudResource extends Resource
{
    protected static ?string $model = Cloud::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Infrastructure';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'The clouds your regions run on: CloudStack, OpenStack or Proxmox. Each connection is checked, and what it supports decides what its regions can offer.';

    protected static ?int $navigationSort = 0;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        $credentials = [];
        foreach (CloudType::cases() as $type) {
            foreach ($type->credentialFields() as $key => $label) {
                $credentials[] = TextInput::make("credentials_input.{$type->value}.{$key}")->label($label)->password()->revealable()->maxLength(500)
                    ->visible(fn (Get $get): bool => $get('type') === $type->value)
                    ->required(fn (string $operation, Get $get): bool => $operation === 'create' && $get('type') === $type->value)
                    ->helperText(fn (string $operation): ?string => $operation === 'edit' ? 'Leave empty to keep the saved one.' : null);
            }
        }

        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(100)->unique(ignoreRecord: true)->placeholder('Mumbai CloudStack'),
            Select::make('type')->label('Cloud')->required()->live()->native(false)
                ->options(collect(CloudType::cases())->mapWithKeys(fn (CloudType $t): array => [$t->value => $t->label().($t->hasConnector() ? '' : ' — connector coming')])->all())
                ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated(fn (string $operation): bool => $operation === 'create')
                ->helperText('Only clouds with a connector can be checked and used by regions.'),
            TextInput::make('endpoint')->label('API address')->url()->maxLength(500)->columnSpanFull()
                ->visible(fn (Get $get): bool => filled($get('type')) && $get('type') !== CloudType::Simulated->value)
                ->required(fn (Get $get): bool => filled($get('type')) && $get('type') !== CloudType::Simulated->value)
                ->placeholder(fn (Get $get): string => match ($get('type')) {
                    'openstack' => 'https://keystone.example.com:5000/v3', 'proxmox' => 'https://pve.example.com:8006', default => 'https://cloud.example.com/client/api',
                }),
            ...$credentials,
        ]);
    }

    /**
     * The credentials to save from a form: the type's fields, keeping a saved value whose field was left empty.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withCredentials(array $data, ?Cloud $existing = null): array
    {
        $type = $existing->type ?? CloudType::from((string) $data['type']);
        $typed = is_array($data['credentials_input'][$type->value] ?? null) ? $data['credentials_input'][$type->value] : [];
        $saved = $existing->credentials ?? [];
        $credentials = [];
        foreach (array_keys($type->credentialFields()) as $key) {
            $value = trim((string) ($typed[$key] ?? ''));
            $credentials[$key] = $value !== '' ? $value : (string) ($saved[$key] ?? '');
        }
        unset($data['credentials_input']);

        return [...$data, 'credentials' => $credentials === [] ? null : $credentials, 'endpoint' => $type === CloudType::Simulated ? null : ($data['endpoint'] ?? null)];
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->paginated([25, 50, 100])
            ->recordUrl(fn (Cloud $record): string => static::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')->weight('semibold')->searchable()->description(fn (Cloud $record): string => $record->type->label()),
                TextColumn::make('endpoint')->label('API address')->fontFamily('mono')->placeholder('—')->limit(50),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => self::statusLabel($state))->color(fn (string $state): string => self::statusColor($state)),
                TextColumn::make('regions_count')->label('Regions')->alignEnd()
                    ->state(fn (Cloud $record): int => Region::query()->where('cloud_id', $record->id)->count()),
                TextColumn::make('last_checked_at')->label('Last checked')->dateTime('j M Y, H:i')->placeholder('Never'),
            ]);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'connected' => 'Connected', 'error' => 'Can\'t connect', 'unsupported' => 'Connector coming', default => 'Not checked',
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'connected' => 'success', 'error' => 'danger', 'unsupported' => 'warning', default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListClouds::route('/'), 'view' => Pages\ViewCloud::route('/{record}')];
    }
}
