<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure;

use App\Filament\Concerns\GatedByRole;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Providers\Setting;

/**
 * Connections (docs/ADMIN_PLAN.md §3): one installation of a provider. Keys are encrypted and never shown again; a
 * CloudStack connection needs its parent domain, and everything else comes from the cloud's inventory.
 */
class ConnectionResource extends Resource
{
    use GatedByRole;

    protected static ?string $model = Connection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Infrastructure';

    /** Shown under the list's title (as CloudBill's page descriptions). */
    public const string DESCRIPTION = 'Each connection is one cloud installation: its address, keys and parent domain, the services it offers, and its settings. Its inventory is read live from the cloud.';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        $provider = static fn (Get $get): ?Provider => is_string($get('provider_id')) ? Provider::query()->whereKey($get('provider_id'))->first() : null;
        $credentials = [];
        foreach (Provider::query()->orderBy('sort')->get() as $p) {
            foreach ($p->definition()->credentials as $key => $label) {
                $credentials[] = TextInput::make("credentials_input.{$p->code}.{$key}")->label($label)->password()->revealable()->maxLength(500)
                    ->visible(fn (Get $get): bool => $get('provider_id') === $p->id && ! $get('simulated'))
                    ->required(fn (string $operation, Get $get): bool => $operation === 'create' && $get('provider_id') === $p->id && ! $get('simulated'))
                    ->helperText(fn (string $operation): ?string => $operation === 'edit' ? 'Leave empty to keep the saved one.' : null);
            }
        }

        return $schema->columns(2)->components([
            Select::make('provider_id')->label('Provider')->required()->live()->native(false)
                ->options(fn (): array => Provider::query()->where('is_enabled', true)->orderBy('sort')->pluck('name', 'id')->all())
                ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated(fn (string $operation): bool => $operation === 'create'),
            TextInput::make('name')->required()->maxLength(100)->unique(ignoreRecord: true)->placeholder('Mumbai CloudStack'),
            TextInput::make('code')->required()->maxLength(40)->regex('/^[a-z0-9][a-z0-9-]*$/')->unique(ignoreRecord: true)->placeholder('cs-mum')
                ->helperText('Lower case, digits and dashes.'),
            Toggle::make('simulated')->label('Simulator (development only)')->live()
                ->visible(fn (Get $get): bool => app()->environment(['local', 'testing']) && $provider($get)?->code === 'cloudstack')
                ->helperText('The built-in simulated CloudStack answers instead of a real one.'),
            TextInput::make('endpoint')->label('API endpoint')->url()->maxLength(500)->columnSpanFull()
                ->visible(fn (Get $get): bool => $provider($get) !== null && ! $get('simulated'))
                ->required(fn (Get $get): bool => $provider($get) !== null && ! $get('simulated'))
                ->placeholder('https://cloud.example.com/client/api'),
            ...$credentials,
            TextInput::make('parent_domain_id')->label('Parent domain ID')->maxLength(100)->columnSpanFull()
                ->visible(fn (Get $get): bool => $provider($get)?->definition()->requiresParentDomain ?? false)
                ->required(fn (Get $get): bool => $provider($get)?->definition()->requiresParentDomain ?? false)
                ->helperText('The domain these keys work in (ROOT\'s ID for root keys). Everything is listed and created in it and below it.'),
            CheckboxList::make('services')->label('Services this connection provides')->columns(2)->columnSpanFull()->required()->bulkToggleable()
                ->options(fn (Get $get): array => $provider($get)?->definition()->services ?? []),
            Toggle::make('is_active')->label('Active: new resources can be created through it')->default(true),
        ]);
    }

    /**
     * The provider's typed settings as fields (lists read from the cloud), and the free settings.
     *
     * @return list<Component>
     */
    public static function settingsFields(Connection $connection): array
    {
        $fields = array_map(static function (Setting $s) use ($connection): Component {
            $name = "settings.{$s->key}";

            return match ($s->type) {
                'boolean' => Toggle::make($name)->label($s->label)->helperText($s->help ?: null),
                'number' => TextInput::make($name)->label($s->label)->numeric()->minValue(1)->helperText($s->help ?: null),
                'choice' => Select::make($name)->label($s->label)->native(false)->options($s->choices)->helperText($s->help ?: null),
                'inventory' => Select::make($name)->label($s->label)->native(false)->searchable()
                    ->options(fn (): array => $s->inventory === null ? [] : app(Connections::class)->options($connection, $s->inventory))
                    ->helperText(trim(($s->help ?: '').' From the cloud\'s '.strtolower($s->inventory?->label() ?? 'inventory').'.')),
                'inventory_multi' => Select::make($name)->label($s->label)->native(false)->multiple()->searchable()
                    ->options(fn (): array => $s->inventory === null ? [] : app(Connections::class)->options($connection, $s->inventory))
                    ->helperText(trim(($s->help ?: '').' From the cloud\'s '.strtolower($s->inventory?->label() ?? 'inventory').'.')),
                default => TextInput::make($name)->label($s->label)->maxLength(500)->helperText($s->help ?: null),
            };
        }, $connection->provider->definition()->settings);

        return [...$fields, KeyValue::make('extra_settings')->label('Other settings')->keyLabel('Key')->valueLabel('Value')->columnSpanFull()
            ->helperText('Anything else the connector reads, as key and value.')];
    }

    /**
     * What to save from the connection form: credentials for the provider (an empty field keeps the saved one).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withCredentials(array $data, ?Connection $existing = null): array
    {
        $provider = $existing->provider ?? Provider::query()->whereKey($data['provider_id'])->firstOrFail();
        $typed = is_array($data['credentials_input'][$provider->code] ?? null) ? $data['credentials_input'][$provider->code] : [];
        $saved = $existing->credentials ?? [];
        $simulated = (bool) ($data['simulated'] ?? $existing->simulated ?? false) && app()->environment(['local', 'testing']);
        $credentials = [];
        foreach (array_keys($provider->definition()->credentials) as $key) {
            $value = trim((string) ($typed[$key] ?? ''));
            $credentials[$key] = $value !== '' ? $value : (string) ($saved[$key] ?? '');
        }
        unset($data['credentials_input']);

        return [...$data, 'simulated' => $simulated, 'credentials' => $simulated ? null : $credentials, 'endpoint' => $simulated ? null : ($data['endpoint'] ?? null)];
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->paginated([25, 50, 100])
            ->recordUrl(fn (Connection $record): string => static::getUrl('view', ['record' => $record]))
            ->modifyQueryUsing(fn ($query) => $query->with('provider'))
            ->columns([
                TextColumn::make('name')->weight('semibold')->searchable()->description(fn (Connection $record): string => $record->provider->name.($record->simulated ? ' · simulator' : '')),
                TextColumn::make('code')->fontFamily('mono')->searchable(),
                TextColumn::make('endpoint')->label('API endpoint')->fontFamily('mono')->placeholder('—')->limit(40),
                TextColumn::make('is_active')->label('Status')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('status')->label('Health')->badge()->formatStateUsing(fn (string $state): string => self::healthLabel($state))->color(fn (string $state): string => self::healthColor($state)),
                TextColumn::make('regions')->label('Regions')->alignEnd()->state(fn (Connection $record): int => Region::query()->where('connection_id', $record->id)->count()),
                TextColumn::make('last_checked_at')->label('Last checked')->dateTime('j M Y, H:i')->placeholder('Never'),
            ]);
    }

    public static function healthLabel(string $status): string
    {
        return match ($status) {
            'connected' => 'Connected', 'error' => 'Can\'t connect', 'unsupported' => 'Connector coming', default => 'Not checked',
        };
    }

    public static function healthColor(string $status): string
    {
        return match ($status) {
            'connected' => 'success', 'error' => 'danger', 'unsupported' => 'warning', default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListConnections::route('/'), 'view' => Pages\ViewConnection::route('/{record}')];
    }
}
