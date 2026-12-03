<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Catalog\BackupPlanResource;
use App\Filament\Resources\Catalog\ImageResource;
use App\Filament\Resources\Catalog\NetworkOfferingResource;
use App\Filament\Resources\Catalog\RegionResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Catalog\StorageClassResource;
use App\Filament\Resources\Infrastructure\ConnectionResource;
use Modules\Catalog\Application\SalesReadiness;
use Modules\Catalog\Domain\ProductOffering;

/** What stops the catalogue from selling, each with how many and where to fix it (docs/ADMIN_PLAN.md §7). */
class ReadyToSell extends NeedsAttention
{
    use Concerns\DashboardSpan;

    protected static function row(): array
    {
        return [NeedsAttention::class, ReadyToSell::class];
    }

    /** Only for staff whose role sees Products (docs/ADMIN_PLAN.md §7.3). */
    public static function canView(): bool
    {
        return auth('staff')->user()?->role->sees('Products') ?? false;
    }

    protected static ?int $sort = 3;

    public function icon(): string
    {
        return 'heroicon-o-shopping-bag';
    }

    public function heading(): string
    {
        return 'Ready to sell';
    }

    public function description(): string
    {
        return 'What keeps products from customers: no region, no price, gone from the cloud, or still hidden.';
    }

    public function allClear(): string
    {
        return 'Everything offered can be sold.';
    }

    public function items(): array
    {
        $icons = ['danger' => 'heroicon-o-exclamation-triangle', 'warning' => 'heroicon-o-exclamation-circle', 'info' => 'heroicon-o-eye-slash'];

        return array_map(fn (array $i): array => ['label' => $i['label'], 'hint' => $i['hint'], 'count' => $i['count'], 'tone' => $i['tone'],
            'icon' => $icons[$i['tone']], 'url' => $this->url($i['key'], $i['type'])], app(SalesReadiness::class)->issues());
    }

    private function url(string $key, ?string $type): string
    {
        return match (true) {
            $key === 'regions.empty' => RegionResource::getUrl('index'),
            $key === 'connections.down' => ConnectionResource::getUrl('index'),
            default => match ($type) {
                ProductOffering::PLAN => SizeResource::getUrl('index'),
                ProductOffering::STORAGE_CLASS => StorageClassResource::getUrl('index'),
                ProductOffering::BACKUP_PLAN => BackupPlanResource::getUrl('index'),
                ProductOffering::NETWORK_TYPE => NetworkOfferingResource::getUrl('index'),
                default => ImageResource::getUrl('index'),
            },
        };
    }
}
