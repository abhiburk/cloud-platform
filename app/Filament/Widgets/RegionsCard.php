<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Catalog\RegionResource;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;

/** Each region with its running machines and recent failures. */
class RegionsCard extends GlanceCard
{
    use Concerns\DashboardSpan;

    protected static function row(): array
    {
        return [BillingCard::class, RegionsCard::class, CloudHealthCard::class];
    }

    /** Only for staff whose role sees Infrastructure (docs/ADMIN_PLAN.md §7.3). */
    public static function canView(): bool
    {
        return auth('staff')->user()?->role->sees('Infrastructure') ?? false;
    }

    protected static ?int $sort = 5;

    protected function card(): array
    {
        $running = Machine::query()->where('status', MachineStatus::Running)->selectRaw('region_id, count(*) as n')->groupBy('region_id')->pluck('n', 'region_id');
        $failed = Machine::query()->where('status', MachineStatus::Failed)->where('updated_at', '>=', now()->subDay())->selectRaw('region_id, count(*) as n')->groupBy('region_id')->pluck('n', 'region_id');
        $rows = array_values(Region::query()->whereNull('missing_at')->orderBy('sort')->orderBy('name')->get()->map(fn (Region $r): array => [
            'label' => $r->name,
            'hint' => ! $r->is_enabled ? 'Hidden from customers' : (($failed[$r->id] ?? 0) > 0 ? $failed[$r->id].' failed in the last 24 h' : 'Healthy'),
            'dot' => ! $r->is_enabled ? 'var(--gray-400)' : (($failed[$r->id] ?? 0) > 0 ? 'var(--warning-500)' : 'var(--success-500)'),
            'value' => ($running[$r->id] ?? 0).' running',
        ])->all());

        return ['icon' => 'heroicon-o-globe-asia-australia', 'heading' => 'Regions', 'description' => null, 'link' => ['label' => 'All regions', 'url' => RegionResource::getUrl('index'), 'external' => false],
            'rows' => $rows, 'note' => null, 'empty' => 'No regions yet: sync the catalogue from the cloud.'];
    }
}
