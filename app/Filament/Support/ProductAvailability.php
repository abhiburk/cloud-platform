<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Throwable;

/**
 * "Availability by region" for anything the customer picks (docs/ADMIN_PLAN.md §3b): per region, the offering of
 * that zone's cloud the product uses, with its status, Make available / Change / Remove, and Suggest matches.
 */
final class ProductAvailability
{
    /**
     * @param  Closure(InventoryItem): string  $describe  the offering in the dropdown
     * @param  Closure(InventoryItem): string  $status  Ready, or what is wrong with the offering for this product
     * @param  Closure(list<InventoryItem>): list<InventoryItem>  $matches  candidates for Suggest matches
     */
    private function __construct(private string $type, private string $productId, private string $productName, private InventoryKind $kind, private string $service,
        private string $noun, private Closure $describe, private Closure $status, private Closure $matches, private ?Closure $usable = null) {}

    public static function plan(Size $plan): self
    {
        $memory = static fn (InventoryItem $i): int => (int) round(((float) ($i->details['Memory'] ?? 0)) * 1024);
        $custom = static fn (InventoryItem $i): bool => ($i->details['CPU'] ?? null) === 'custom';

        return new self(ProductOffering::PLAN, $plan->id, $plan->name, InventoryKind::ComputeOfferings, 'virtual_machines', 'compute offering',
            static fn (InventoryItem $i): string => $i->name.' · '.($i->details['CPU'] ?? '?').' vCPU · '.($i->details['Memory'] ?? '?'),
            // A custom plan runs only on a custom offering (the customer's vCPU and memory are sent with it).
            static fn (InventoryItem $i): string => $plan->is_custom ? ($custom($i) ? 'Ready' : 'Fixed size (needs a custom offering)')
                : ($custom($i) ? 'Ready (custom)' : ((int) ($i->details['CPU'] ?? 0) === $plan->cpu && $memory($i) === $plan->memory_mb ? 'Ready' : 'Specs differ')),
            static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => $plan->is_custom ? $custom($i) : (! $custom($i) && (int) ($i->details['CPU'] ?? 0) === $plan->cpu
                && $memory($i) === $plan->memory_mb && (int) ($i->details['Root disk'] ?? 0) === $plan->disk_gb))),
            $plan->is_custom ? $custom : null);
    }

    /** The block for any product the admin lists (plan, storage class, backup plan, network type, OS version). */
    public static function of(Model $product): self
    {
        return match (true) {
            $product instanceof Size => self::plan($product),
            $product instanceof VolumePlan => self::volumePlan($product),
            $product instanceof Image => self::image($product),
            $product instanceof NetworkOffering => self::networkType($product),
            $product instanceof Extra && $product->kind === Extra::BACKUP_PLAN => self::backupPlan($product),
            $product instanceof Extra => self::storageClass($product),
            default => throw new \LogicException('Not a product.'),
        };
    }

    public static function storageClass(Extra $class): self
    {
        $custom = static fn (InventoryItem $i): bool => ($i->details['Size'] ?? null) === 'custom';
        // Words of the class's name and code ("SSD", "nvme"…) found in the offering's name or storage tags.
        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($class->name.' '.$class->code)) ?: [], static fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, ['block', 'storage', 'disk', 'volume'], true));
        $mentions = static fn (InventoryItem $i): bool => array_filter($words, static fn (string $w): bool => str_contains(strtolower($i->name.' '.($i->details['Tags'] ?? '').' '.($i->details['Storage tags'] ?? '')), $w)) !== [];

        return new self(ProductOffering::STORAGE_CLASS, $class->id, $class->name, InventoryKind::DiskOfferings, 'volumes', 'disk offering',
            static fn (InventoryItem $i): string => $i->name.' · '.($i->details['Size'] ?? '?').(filled($tags = $i->details['Tags'] ?? $i->details['Storage tags'] ?? '') ? " · tags {$tags}" : ''),
            static fn (InventoryItem $i): string => $custom($i) ? 'Ready' : 'Fixed size (needs a custom-size offering)',
            static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => $custom($i) && $mentions($i))));
    }

    public static function volumePlan(VolumePlan $plan): self
    {
        $size = static fn (InventoryItem $i): ?int => is_numeric($n = preg_replace('/[^0-9]/', '', (string) ($i->details['Size'] ?? ''))) && ($i->details['Size'] ?? null) !== 'custom' ? (int) $n : null;

        return new self(ProductOffering::VOLUME_PLAN, $plan->id, $plan->name, InventoryKind::DiskOfferings, 'volumes', 'disk offering',
            static fn (InventoryItem $i): string => $i->name.' · '.($i->details['Size'] ?? '?').(filled($tags = $i->details['Tags'] ?? $i->details['Storage tags'] ?? '') ? " · tags {$tags}" : ''),
            static fn (InventoryItem $i): string => ($i->details['Size'] ?? null) === 'custom' ? 'Custom size (needs a fixed-size offering)' : ($size($i) === $plan->size_gb ? 'Ready' : 'Size differs'),
            static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => $size($i) === $plan->size_gb)));
    }

    public static function backupPlan(Extra $plan): self
    {
        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($plan->name.' '.$plan->code)) ?: [], static fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, ['backup', 'backups', 'plan'], true));

        return new self(ProductOffering::BACKUP_PLAN, $plan->id, $plan->name, InventoryKind::BackupOfferings, 'backups', 'backup offering',
            static fn (InventoryItem $i): string => $i->name.(filled($p = $i->details['Provider'] ?? '') ? " · {$p}" : ''),
            static fn (InventoryItem $i): string => 'Ready',
            static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => array_filter($words, static fn (string $w): bool => str_contains(strtolower($i->name.' '.($i->details['Description'] ?? '')), $w)) !== [])));
    }

    public static function networkType(NetworkOffering $type): self
    {
        // A VPC type maps to the zone's VPC offerings; a private network type to its isolated network offerings.
        if ($type->kind === NetworkOffering::VPC) {
            return new self(ProductOffering::NETWORK_TYPE, $type->id, $type->name, InventoryKind::VpcOfferings, 'vpc', 'VPC offering',
                static fn (InventoryItem $i): string => $i->name.(filled($s = $i->details['Services'] ?? '') ? " · {$s}" : ''),
                static fn (InventoryItem $i): string => 'Ready',
                static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => mb_strtolower($i->name) === mb_strtolower($type->name) || count($items) === 1)));
        }
        // A shared type is a network staff created in the zone's cloud; an L2 type maps to an L2 network offering.
        if ($type->kind === NetworkOffering::SHARED) {
            return new self(ProductOffering::NETWORK_TYPE, $type->id, $type->name, InventoryKind::SharedNetworks, 'shared_networks', 'shared network',
                static fn (InventoryItem $i): string => $i->name.(filled($c = $i->details['CIDR'] ?? '') ? " · {$c}" : ''),
                static fn (InventoryItem $i): string => 'Ready',
                static fn (array $items): array => count($items) === 1 ? $items : array_values(array_filter($items, static fn (InventoryItem $i): bool => mb_strtolower($i->name) === mb_strtolower($type->name))));
        }
        if ($type->kind === NetworkOffering::L2) {
            $l2 = static fn (InventoryItem $i): bool => strcasecmp((string) ($i->details['Type'] ?? ''), 'L2') === 0;

            return new self(ProductOffering::NETWORK_TYPE, $type->id, $type->name, InventoryKind::NetworkOfferings, 'l2_networks', 'L2 network offering',
                static fn (InventoryItem $i): string => $i->name.' · '.($i->details['Type'] ?? '?'),
                static fn (InventoryItem $i): string => $l2($i) ? 'Ready' : 'Not an L2 network offering',
                static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => $l2($i) && (mb_strtolower($i->name) === mb_strtolower($type->name) || count(array_filter($items, $l2)) === 1))));
        }
        $isolated = static fn (InventoryItem $i): bool => strcasecmp((string) ($i->details['Type'] ?? 'Isolated'), 'Isolated') === 0 && in_array($i->details['For VPC'] ?? false, [false, 'false', 'no', ''], true);

        return new self(ProductOffering::NETWORK_TYPE, $type->id, $type->name, InventoryKind::NetworkOfferings, 'isolated_networks', 'network offering',
            static fn (InventoryItem $i): string => $i->name.(filled($s = $i->details['Services'] ?? '') ? " · {$s}" : ''),
            static fn (InventoryItem $i): string => $isolated($i) ? 'Ready' : 'Not an isolated network offering',
            static fn (array $items): array => array_values(array_filter($items, static fn (InventoryItem $i): bool => $isolated($i)
                && (mb_strtolower($i->name) === mb_strtolower($type->name) || $i->id === $type->provider_offering_id))));
    }

    public static function image(Image $image): self
    {
        $same = static fn (InventoryItem $i): bool => mb_strtolower(trim($i->name)) === mb_strtolower(trim($image->name));

        return new self(ProductOffering::IMAGE, $image->id, $image->name, InventoryKind::Templates, 'virtual_machines', 'template',
            static fn (InventoryItem $i): string => $i->name.(filled($os = $i->details['OS'] ?? '') ? " · {$os}" : ''),
            static fn (InventoryItem $i): string => in_array($i->details['Ready'] ?? true, [false, 'false', 'no'], true) ? 'Template not ready' : 'Ready',
            static fn (array $items): array => array_values(array_filter($items, $same)));
    }

    /** @return array{query: Closure(): Builder<Region>, columns: list<TextColumn>, sort: string, empty: string, actions: list<Action>} */
    public function table(): array
    {
        return [
            'query' => fn (): Builder => Region::query()->with('connection.provider')->whereHas('connection', fn ($q) => $q->whereJsonContains('services', $this->service)),
            'sort' => 'sort', 'empty' => 'No region runs on a connection that provides this service yet.',
            'columns' => [
                TextColumn::make('name')->label('Region')->weight('semibold')->description(fn (Region $r): string => $r->code.($r->is_enabled ? '' : ' · hidden')),
                TextColumn::make('connection.name')->label('Connection'),
                TextColumn::make('offering')->label(ucfirst($this->noun))->placeholder('—')->state(fn (Region $r): ?string => $this->offeringName($r)),
                TextColumn::make('status')->label('Status')->badge()->state(fn (Region $r): string => $this->status($r))
                    ->color(fn (string $state): string => str_starts_with($state, 'Ready') ? 'success' : ($state === 'Not available here' ? 'gray' : 'danger')),
            ],
            'actions' => [$this->set(), $this->remove()],
        ];
    }

    /** In each region without one (or only the region given), the only matching offering of its cloud. Returns how many were set. */
    public function suggest(?string $regionId = null): int
    {
        $set = 0;
        foreach (Region::query()->with('connection.provider')->when($regionId !== null, fn ($q) => $q->whereKey($regionId))->get() as $region) {
            if ($region->connection === null || ! $region->connection->offers($this->service) || $this->mapped($region) !== null) {
                continue;
            }
            $matches = ($this->matches)($this->inventory($region));
            if (count($matches) === 1) {
                $this->map($region, $matches[0]);
                $set++;
            }
        }

        return $set;
    }

    /**
     * Uses the cloud offering $offeringId in every region of the connection that offers this service (a product just made
     * from it): mapped where that region's cloud lists it. Returns how many regions.
     */
    public function mapEverywhere(string $connectionId, string $offeringId): int
    {
        $set = 0;
        foreach (Region::query()->with('connection.provider')->where('connection_id', $connectionId)->get() as $region) {
            if ($region->connection === null || ! $region->connection->offers($this->service)) {
                continue;
            }
            $item = collect($this->inventory($region))->firstWhere('id', $offeringId);
            if ($item !== null && ($this->usable === null || ($this->usable)($item))) {
                $this->map($region, $item);
                $set++;
            }
        }

        return $set;
    }

    private function set(): Action
    {
        return Action::make('setOffering')->label(fn (Region $record): string => $this->mapped($record) === null ? 'Make available' : 'Change')
            ->icon('heroicon-o-pencil-square')->modalHeading(fn (Region $record): string => "{$this->productName} in {$record->name}")
            ->modalDescription("The {$this->noun} of this zone's cloud that {$this->productName} uses here.")
            ->fillForm(fn (Region $record): array => ['offering_id' => $this->mapped($record)?->offering_id])
            ->schema(fn (Region $record): array => [Select::make('offering_id')->label(ucfirst($this->noun))->required()->native(false)->searchable()
                ->options(fn (): array => collect($this->inventory($record))->filter(fn (InventoryItem $i): bool => $this->usable === null || ($this->usable)($i))->mapWithKeys(fn (InventoryItem $i): array => [$i->id => ($this->describe)($i)])->all())])
            ->action(function (Region $record, array $data): void {
                $item = collect($this->inventory($record))->firstWhere('id', $data['offering_id']);
                if ($item !== null && ($this->usable === null || ($this->usable)($item))) {
                    $this->map($record, $item);
                    Notification::make()->success()->title("{$this->productName} is available in {$record->name}")->send();
                }
            });
    }

    private function remove(): Action
    {
        return Action::make('removeOffering')->label('Remove')->icon('heroicon-o-x-mark')->color('danger')->requiresConfirmation()
            ->visible(fn (Region $record): bool => $this->mapped($record) !== null)
            ->modalDescription('Customers can no longer choose it here. What they already have keeps running.')
            ->action(fn (Region $record) => ProductOffering::query()->where('product_type', $this->type)->where('product_id', $this->productId)->where('region_id', $record->id)->delete());
    }

    private function map(Region $region, InventoryItem $item): void
    {
        ProductOffering::query()->updateOrCreate(['product_type' => $this->type, 'product_id' => $this->productId, 'region_id' => $region->id],
            ['offering_id' => $item->id, 'details' => ['name' => $item->name, 'custom' => $this->kind === InventoryKind::ComputeOfferings && ($item->details['CPU'] ?? null) === 'custom']]);
    }

    private function mapped(Region $region): ?ProductOffering
    {
        return ProductOffering::for($this->type, $this->productId, $region->id);
    }

    private function offeringName(Region $region): ?string
    {
        $mapped = $this->mapped($region);

        return $mapped === null ? null : (string) ($mapped->details['name'] ?? $mapped->offering_id);
    }

    private function status(Region $region): string
    {
        $mapped = $this->mapped($region);
        if ($mapped === null) {
            return 'Not available here';
        }
        $item = collect($this->inventory($region))->firstWhere('id', $mapped->offering_id);

        return $item === null ? 'Offering missing in the cloud' : ($this->status)($item);
    }

    /** @return list<InventoryItem> the region's offerings of this kind (cached), none when its cloud cannot be read */
    private function inventory(Region $region): array
    {
        try {
            if ($region->connection === null) {
                return [];
            }
            $items = app(Connections::class)->inventory($region->connection, $this->kind);
            if (! in_array($this->kind, [InventoryKind::Templates, InventoryKind::BackupOfferings, InventoryKind::SharedNetworks], true)) {
                return $items;
            }
            // Templates and backup offerings are listed per zone: only the region's.
            $zone = collect(app(Connections::class)->inventory($region->connection, InventoryKind::Zones))->firstWhere('id', $region->provider_zone_id)?->name;

            return array_values(array_filter($items, static fn (InventoryItem $i): bool => ($i->details['Zone'] ?? $zone) === $zone));
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }
}
