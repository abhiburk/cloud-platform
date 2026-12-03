<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Support\TicketResource;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Organizations\Domain\Organization;
use Modules\Support\Domain\Ticket;

/** Four figures for the chosen period, each with a per-day chart (canvas option B). */
class KpiOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $period = Period::of($this->pageFilters['period'] ?? '7');
        $organizations = Organization::query()->where('created_at', '>=', $period->from)->pluck('created_at');
        $machines = Machine::query()->where('created_at', '>=', $period->from)->pluck('created_at');
        $tickets = Ticket::query()->where('created_at', '>=', $period->from)->get(['created_at', 'respond_by', 'first_response_at']);
        $onTime = $tickets->filter(fn (Ticket $t): bool => $t->first_response_at !== null && ($t->respond_by === null || $t->first_response_at->lte($t->respond_by)))->count();
        $count = static fn (MachineStatus ...$s): int => Machine::query()->whereIn('status', $s)->count();

        return [
            Stat::make('New organizations', (string) $organizations->count())->description("Sign-ups per day, {$period->label}")
                ->chart($period->perDay($organizations))->color('primary')->url(OrganizationResource::getUrl('index')),
            Stat::make('Machines created', (string) $machines->count())->description("Per day, {$period->label}")
                ->chart($period->perDay($machines))->color('primary'),
            Stat::make('Running machines', (string) $count(MachineStatus::Running))
                ->description($count(MachineStatus::Stopped).' stopped · '.$count(MachineStatus::Provisioning, MachineStatus::Starting).' starting'),
            Stat::make('Tickets opened', (string) $tickets->count())->description("{$onTime} answered within target")
                ->chart($period->perDay($tickets->pluck('created_at')))->color('primary')->url(TicketResource::getUrl('index')),
        ];
    }
}
