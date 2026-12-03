<?php

declare(strict_types=1);

namespace App\Filament\Resources\Catalog\Pages;

use App\Filament\Resources\Catalog\RegionResource;
use App\Filament\Resources\DetailRecordPage;
use App\Filament\Support\RegionProducts;
use Filament\Actions\EditAction;
use LogicException;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Network\Domain\Network;
use Modules\Storage\Domain\Volume;
use Throwable;

/** One region = one zone of a connection (CloudBill's detail layout): where it runs, then its services and their choices here. */
class ViewRegion extends DetailRecordPage
{
    protected static string $resource = RegionResource::class;

    public function getTitle(): string
    {
        return $this->region()->name;
    }

    protected function summary(): array
    {
        $r = $this->region();
        try {
            $zone = app(Connections::class)->places($r->connection ?? throw new LogicException('No connection.'))[$r->provider_zone_id] ?? 'Not found in the cloud';
        } catch (Throwable) {
            $zone = $r->provider_zone_id;
        }

        return [
            'icon' => 'heroicon-o-globe-asia-australia',
            'chips' => array_values(array_filter([[$r->code, null], [$r->is_enabled ? 'Offered' : 'Hidden', $r->is_enabled ? 'success' : null],
                $r->missing_at !== null ? ['Gone from the cloud', 'danger'] : null,
                // What customers can't buy here yet (no offered, priced product with an offering in this region).
                ...array_map(static fn (string $kind): array => ["No {$kind} sold", 'warning'], array_map(strtolower(...), RegionProducts::gaps($r->id)))])),
            'description' => trim(($r->location ?? '').' · Customers see it with '.($r->icon_path !== null ? 'its own icon.' : ($r->country_code !== null ? "the {$r->country_code} flag." : 'no flag (set a country or an icon).')), ' ·'),
            'stats' => [
                [Machine::query()->where('region_id', $r->id)->where('status', MachineStatus::Running)->count(), 'Running machines'],
                [Volume::query()->where('region_id', $r->id)->whereNull('removed_at')->count(), 'Volumes'],
                [Network::query()->where('region_id', $r->id)->whereNull('removed_at')->count(), 'Networks'],
            ],
            'details' => [
                ['Connection', (string) $r->connection?->name],
                ['Zone in the cloud', $zone],
                ['Country', (string) ($r->country_code ?? '—')],
                ['Order', (string) $r->sort],
            ],
        ];
    }

    protected function sections(): array
    {
        return [['scope' => 'region.products', 'title' => 'Sold in this region', 'icon' => 'heroicon-o-shopping-bag',
            'description' => 'Every product with a cloud offering in this zone, and whether customers see it. Open a product to change its offering here.'],
            ['scope' => 'region.services', 'title' => 'Services in this region', 'icon' => 'heroicon-o-square-3-stack-3d',
                'description' => 'What the region\'s connection provides here, whether you offer it (Services & pricing → Cloud services), and its choices in this zone.']];
    }

    protected function getHeaderActions(): array
    {
        return [EditAction::make()->icon('heroicon-o-pencil-square')];
    }

    private function region(): Region
    {
        $record = $this->getRecord();

        return $record instanceof Region ? $record->loadMissing('connection.provider') : throw new LogicException('Not a region.');
    }
}
