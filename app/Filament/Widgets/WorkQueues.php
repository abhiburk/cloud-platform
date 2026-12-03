<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Orders\AddonOrderResource;
use App\Filament\Resources\Orders\OneTimeOrderResource;
use App\Filament\Resources\Orders\ServiceOrderResource;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Quotas\QuotaRequestResource;
use App\Filament\Resources\Support\TicketResource;
use Carbon\CarbonInterface;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Modules\Billing\Domain\KycCheck;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineStatus;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Domain\QuotaRequest;
use Modules\Support\Domain\Ticket;

/** What staff need to do, as tabs over one list, oldest first (canvas option B). */
class WorkQueues extends Widget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.work-queues';

    public string $queue = 'identity';

    private const int SHOWN = 6;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $orders = MachineAddon::query()->where('status', 'pending')->count()
            + ServiceSubscription::query()->where('status', 'pending')->count() + ServiceOrder::query()->where('status', 'requested')->count();
        $tabs = [
            'identity' => ['Identity checks', KycCheck::query()->where('status', 'pending')->count()],
            'quota' => ['Quota requests', QuotaRequest::query()->where('status', 'pending')->count()],
            'tickets' => ['Tickets', Ticket::query()->where('status', 'open')->count()],
            'orders' => ['Orders', $orders],
            'failed' => ['Failed machines', Machine::query()->where('status', MachineStatus::Failed)->where('updated_at', '>=', now()->subDays(7))->count()],
        ];
        if (! isset($tabs[$this->queue])) {
            $this->queue = 'identity';
        }

        return ['tabs' => $tabs, 'rows' => $this->rows(), 'all' => $this->allUrl()];
    }

    /** @return list<array{title: string, sub: string, when: string, url: string, tone: string|null}> */
    private function rows(): array
    {
        $row = static fn (string $org, string $sub, ?CarbonInterface $at, string $url, ?string $title = null, ?string $tone = null): array => compact('org', 'sub', 'at', 'url', 'title', 'tone');
        /** @var Collection<int, array{org: string, sub: string, at: CarbonInterface|null, url: string, title: string|null, tone: string|null}> $rows */
        $rows = match ($this->queue) {
            'identity' => KycCheck::query()->where('status', 'pending')->oldest()->limit(self::SHOWN)->get()
                ->map(fn (KycCheck $k): array => $row($k->organization_id, ucfirst(str_replace('_', ' ', (string) $k->method)).' · waiting for review', $k->created_at,
                    OrganizationResource::getUrl('view', ['record' => $k->organization_id]))),
            'quota' => QuotaRequest::query()->where('status', 'pending')->oldest()->limit(self::SHOWN)->get()
                ->map(fn (QuotaRequest $q): array => $row($q->organization_id, str_replace('_', ' ', $q->resource).': '.($q->current_limit ?? '—').' → '.$q->requested_limit,
                    $q->created_at, QuotaRequestResource::getUrl('index'))),
            'tickets' => Ticket::query()->where('status', 'open')->orderByRaw('respond_by asc nulls last')->limit(self::SHOWN)->get()
                ->map(fn (Ticket $t): array => $row($t->organization_id, ucfirst($t->priority).' · '.self::target($t), $t->last_message_at,
                    TicketResource::getUrl('view', ['record' => $t]), 'T-'.$t->number.' · '.$t->subject, $t->respond_by?->isPast() ? 'danger' : null)),
            'orders' => collect([
                ...MachineAddon::query()->where('status', 'pending')->oldest()->limit(self::SHOWN)->get()
                    ->map(fn (MachineAddon $a): array => $row($a->organization_id, 'Machine add-on: '.$a->name, $a->created_at, AddonOrderResource::getUrl('index'))),
                ...ServiceSubscription::query()->where('status', 'pending')->oldest()->limit(self::SHOWN)->get()
                    ->map(fn (ServiceSubscription $s): array => $row($s->organization_id, 'Account service: '.$s->name, $s->created_at, ServiceOrderResource::getUrl('index'))),
                ...ServiceOrder::query()->where('status', 'requested')->oldest()->limit(self::SHOWN)->get()
                    ->map(fn (ServiceOrder $o): array => $row($o->organization_id, 'One-time service: '.$o->name, $o->created_at, OneTimeOrderResource::getUrl('index'))),
            ])->sortBy(fn (array $r): int => $r['at']?->getTimestamp() ?? 0)->take(self::SHOWN)->values(),
            default => Machine::query()->with('region')->where('status', MachineStatus::Failed)->where('updated_at', '>=', now()->subDays(7))->latest('updated_at')->limit(self::SHOWN)->get()
                ->map(fn (Machine $m): array => $row($m->organization_id, 'Failed in '.$m->region->name.($m->failure_message ? ': '.$m->failure_message : ''), $m->updated_at,
                    OrganizationResource::getUrl('view', ['record' => $m->organization_id]), $m->name, 'danger')),
        };
        $names = Organization::query()->whereIn('id', $rows->pluck('org')->unique()->all())->pluck('name', 'id');
        $zone = config()->string('app.timezone');

        return array_values($rows->map(fn (array $r): array => [
            'title' => $r['title'] ?? (string) ($names[$r['org']] ?? 'Organization'),
            'sub' => $r['title'] === null ? $r['sub'] : ($names[$r['org']] ?? '').' · '.$r['sub'],
            'when' => $r['at'] === null ? '' : $r['at']->setTimezone($zone)->format('j M, H:i'),
            'url' => $r['url'], 'tone' => $r['tone'],
        ])->all());
    }

    private static function target(Ticket $ticket): string
    {
        return match (true) {
            $ticket->respond_by === null => 'no target',
            $ticket->respond_by->isPast() => 'past its target',
            default => 'answer by '.$ticket->respond_by->timezone(config()->string('app.timezone'))->format('j M, H:i'),
        };
    }

    private function allUrl(): string
    {
        return match ($this->queue) {
            'identity' => OrganizationResource::getUrl('index', ['filters' => ['identity_review' => ['isActive' => true]]]),
            'quota' => QuotaRequestResource::getUrl('index'),
            'tickets' => TicketResource::getUrl('index'),
            'orders' => AddonOrderResource::getUrl('index'),
            default => OrganizationResource::getUrl('index'),
        };
    }
}
