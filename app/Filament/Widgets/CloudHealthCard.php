<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Infrastructure\ConnectionResource;
use Modules\Infrastructure\Domain\Connection;

/** Each cloud connection's health on the dashboard (docs/ADMIN_PLAN.md §7.7), as the 5-minute health check last saw it. */
class CloudHealthCard extends GlanceCard
{
    use Concerns\DashboardSpan;

    protected static function row(): array
    {
        return [BillingCard::class, RegionsCard::class, CloudHealthCard::class];
    }

    protected static ?int $sort = 6;

    public static function canView(): bool
    {
        return auth('staff')->user()?->role->sees('Infrastructure') ?? false;
    }

    protected function card(): array
    {
        $rows = array_values(Connection::query()->with('provider')->where('is_active', true)->orderBy('name')->get()->map(fn (Connection $c): array => [
            'label' => $c->name,
            'hint' => match ($c->status) {
                'connected' => 'Checked '.($c->last_checked_at?->diffForHumans() ?? 'never'),
                'unchecked' => 'Not checked yet',
                default => mb_strimwidth((string) ($c->last_error ?? 'Not reachable'), 0, 90, '…'),
            },
            'dot' => match ($c->status) {
                'connected' => 'var(--success-500)', 'unchecked', 'unsupported' => 'var(--gray-400)', default => 'var(--danger-500)'
            },
            'value' => ucfirst($c->status),
            'url' => ConnectionResource::getUrl('view', ['record' => $c]),
        ])->all());

        return ['icon' => 'heroicon-o-signal', 'heading' => 'Cloud health', 'description' => null,
            'link' => ['label' => 'Connections', 'url' => ConnectionResource::getUrl('index'), 'external' => false],
            'rows' => $rows, 'note' => 'Checked every 5 minutes; staff hear when one goes down.', 'empty' => 'No connections yet.'];
    }
}
