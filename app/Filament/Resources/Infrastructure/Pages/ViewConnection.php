<?php

declare(strict_types=1);

namespace App\Filament\Resources\Infrastructure\Pages;

use App\Filament\Resources\DetailRecordPage;
use App\Filament\Resources\Infrastructure\ConnectionResource;
use App\Filament\Widgets\InventoryTable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use LogicException;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Providers\Setting;
use Modules\Infrastructure\Services\Definitions as ServiceCatalog;
use Throwable;

/** One connection (CloudBill's detail layout): status, services and settings, its live inventory, then its regions. */
class ViewConnection extends DetailRecordPage
{
    protected static string $resource = ConnectionResource::class;

    public function getTitle(): string
    {
        return $this->connection()->name;
    }

    protected function summary(): array
    {
        $c = $this->connection();
        $definition = $c->provider->definition();
        $regions = Region::query()->where('connection_id', $c->id)->pluck('id');
        $value = fn (Setting $s, mixed $v): string => match (true) {
            $v === null || $v === '' => $s->type === 'choice' ? (string) ($s->choices[''] ?? 'Not set') : 'Not set',
            $s->type === 'boolean' => $v ? 'Yes' : 'No',
            $s->type === 'choice' => (string) ($s->choices[(string) $v] ?? $v),
            // A choice from the cloud: its name there (the inventory is cached), else its ID.
            $s->type === 'inventory' && $s->inventory !== null && $c->status === 'connected' => app(Connections::class)->options($c, $s->inventory)[(string) $v] ?? (string) $v,
            default => (string) $v,
        };

        return [
            'icon' => 'heroicon-o-server-stack',
            'chips' => [[$c->provider->name.($c->simulated ? ' · simulator' : ''), null], [$c->is_active ? 'Active' : 'Inactive', $c->is_active ? 'success' : null],
                [ConnectionResource::healthLabel($c->status), match ($c->status) {
                    'connected' => 'success', 'error' => 'danger', 'unsupported' => 'warning', default => null
                }]],
            'description' => match ($c->status) {
                'connected' => 'Reachable with these keys, in the parent domain. Its zones, offerings, templates and storage are listed below from the cloud.',
                'unsupported' => $c->last_error,
                'error' => 'The last check failed: '.$c->last_error,
                default => 'Not checked yet. Use "Check now".',
            },
            'stats' => [
                [$regions->count(), 'Regions', Region::query()->where('connection_id', $c->id)->where('is_enabled', true)->count().' offered'],
                [Machine::query()->whereIn('region_id', $regions)->where('status', MachineStatus::Running)->count(), 'Running machines'],
                [count($c->services), 'Services offered', 'of '.count($definition->services)],
            ],
            'details' => [
                ['Code', $c->code],
                ['API endpoint', (string) ($c->endpoint ?? ($c->simulated ? 'Simulator' : '—'))],
                ['Parent domain', $this->domain()],
                ['Last checked', $c->last_checked_at?->timezone(config()->string('app.timezone'))->format('j M Y, H:i') ?? 'Never'],
                // Per category, e.g. "Compute 9 of 9"; the full list is in Edit and in Catalog → Cloud services.
                ['Services', array_values(collect(ServiceCatalog::all())->filter(fn ($d): bool => in_array($c->provider->code, $d->providers, true))->groupBy(fn ($d): string => $d->category)
                    ->map(fn ($group, string $category): string => ServiceCatalog::CATEGORIES[$category].' '.$group->filter(fn ($d): bool => in_array($d->key, $c->services, true))->count().' of '.$group->count())->all())],
                ['Settings', [...array_map(static fn (Setting $s): string => $s->label.': '.$value($s, $c->setting($s->key)), $definition->settings),
                    ...array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($c->extra_settings), $c->extra_settings)]],
            ],
        ];
    }

    protected function sections(): array
    {
        return [];   // the Zones card shows each zone's region
    }

    public function content(Schema $schema): Schema
    {
        $id = $this->connection()->id;
        $card = fn (string $title, string $description, string $icon, array $kinds): Section => Section::make($title)->description($description)->icon($icon)->compact()
            ->extraAttributes(['class' => 'cb-detail-section'])->visible(fn (): bool => $this->connection()->status === 'connected')
            ->schema([count($kinds) === 1
                ? Livewire::make(InventoryTable::class, ['connectionId' => $id, 'kind' => $kinds[0]->value])->key("inv-{$kinds[0]->value}")
                : Tabs::make($title)->contained(false)->tabs(array_map(static fn (InventoryKind $k): Tab => Tab::make($k->label())
                    ->schema([Livewire::make(InventoryTable::class, ['connectionId' => $id, 'kind' => $k->value])->lazy()->key("inv-{$k->value}")]), $kinds))]);

        // Read live from the cloud in the parent domain (kept a few minutes); every picker in the catalogue chooses from these.
        return $schema->components([
            View::make('filament.detail-summary')->viewData($this->summary()),
            $card('Zones', 'Each zone can be one region customers choose. "Use as region" adds it, hidden until you offer it.', 'heroicon-o-globe-asia-australia', [InventoryKind::Zones]),
            $card('Offerings', 'What plans, storage classes, networks and backups are built from.', 'heroicon-o-rectangle-stack',
                [InventoryKind::ComputeOfferings, InventoryKind::DiskOfferings, InventoryKind::NetworkOfferings, InventoryKind::VpcOfferings, InventoryKind::BackupOfferings]),
            $card('Images', 'Templates and ISOs machines can start from.', 'heroicon-o-command-line', [InventoryKind::Templates, InventoryKind::Isos]),
            $card('Storage', 'Where disks and objects are kept. Primary storage needs root administrator keys to be listed.', 'heroicon-o-circle-stack',
                [InventoryKind::PrimaryStorage, InventoryKind::ObjectStorage]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('check')->label('Check now')->icon('heroicon-o-signal')->color('gray')
                ->action(function (Connections $connections): void {
                    $ok = $connections->check($this->connection());
                    Notification::make()->{$ok ? 'success' : 'danger'}()->title($ok ? 'Connected' : 'Not connected')->body($ok ? null : $this->connection()->last_error)->send();
                }),
            Action::make('settings')->label('Settings')->icon('heroicon-o-adjustments-horizontal')->color('gray')
                ->modalDescription('This provider\'s settings for this connection. Lists come from the cloud.')
                ->fillForm(fn (): array => ['settings' => collect($this->connection()->provider->definition()->settings)->mapWithKeys(fn (Setting $s): array => [$s->key => $this->connection()->setting($s->key)])->all(),
                    'extra_settings' => $this->connection()->extra_settings])
                ->schema(fn (): array => ConnectionResource::settingsFields($this->connection()))
                ->action(function (array $data): void {
                    $this->connection()->update(['settings' => array_filter((array) ($data['settings'] ?? []), static fn (mixed $v): bool => $v !== null), 'extra_settings' => (array) ($data['extra_settings'] ?? [])]);
                    Notification::make()->success()->title('Settings saved')->send();
                }),
            Action::make('import')->label('Import zones as regions')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->visible(fn (): bool => $this->connection()->status === 'connected')
                ->requiresConfirmation()->modalDescription('Adds a hidden region for each zone of this connection that is not a region yet. You then rename, set the country and offer each one.')
                ->action(function (CatalogSync $sync): void {
                    try {
                        $added = $sync->import($this->connection());
                        Notification::make()->success()->title($added === 0 ? 'Nothing new' : "{$added} region(s) added, hidden")->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title('The cloud could not be reached')->send();
                    }
                }),
            EditAction::make()->icon('heroicon-o-pencil-square')
                ->using(fn (Connection $record, array $data): Connection => tap($record)->update(ConnectionResource::withCredentials($data, $record)))
                ->after(fn (Connection $record, Connections $connections) => $connections->check($record)),
            ActionGroup::make([
                DeleteAction::make()->visible(fn (): bool => ! Region::query()->where('connection_id', $this->connection()->id)->exists())
                    ->modalDescription('Removes this connection. Only a connection without regions can be removed.'),
            ])->icon('heroicon-m-ellipsis-vertical')->color('gray')->tooltip('More'),
        ];
    }

    /** The parent domain's name and path, and how many domains are below it (from the cloud). */
    private function domain(): string
    {
        $c = $this->connection();
        if ($c->parent_domain_id === null) {
            return '—';
        }
        try {
            $domains = $c->status === 'connected' ? app(Connections::class)->inventory($c, InventoryKind::Domains) : [];
        } catch (Throwable) {
            $domains = [];
        }
        $own = collect($domains)->firstWhere('id', $c->parent_domain_id);

        return $own === null ? $c->parent_domain_id : $own->name.' ('.($own->details['Path'] ?? '').')'.(count($domains) > 1 ? ' · '.(count($domains) - 1).' below it' : '');
    }

    private function connection(): Connection
    {
        $record = $this->getRecord();

        return $record instanceof Connection ? $record->loadMissing('provider') : throw new LogicException('Not a connection.');
    }
}
