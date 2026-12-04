<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Resources\Infrastructure\ConnectionResource;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Notifications\StaffAlert;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Modules\Compute\Application\Machines;
use Modules\Compute\Domain\Machine;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Domain\Connection;
use Modules\Network\Application\Networks;
use Modules\Network\Application\Vpcs;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\Vpc;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Volume;
use Throwable;

/**
 * Resources the cloud no longer has (a test cloud's reset, staff deleting them in the cloud): seen missing, then still
 * missing an hour later, they are marked gone, so their billing ends. Only on connections that pass their health
 * check (reachable, parent domain there): wrong keys or an outage never make everything look gone. An error asking
 * about one resource leaves it as it is.
 */
#[Signature('platform:cloud:reconcile')]
#[Description('Mark resources the cloud no longer has as gone (after an hour of being missing), ending their billing')]
final class ReconcileCloudCommand extends Command
{
    public const int GRACE_MINUTES = 60;

    public function handle(Connections $connections): int
    {
        $healthy = Connection::query()->with('provider')->where('is_active', true)->get()->filter(fn (Connection $c): bool => $connections->check($c))->pluck('id')->all();
        $gone = [];
        $check = function (iterable $rows, string $service, Closure $exists, Closure $markGone) use ($connections, $healthy, &$gone): void {
            foreach ($rows as $row) {
                /** @var Machine|Volume|Network|Vpc $row */
                if (! in_array($connections->connectionId($row->region_id, $service), $healthy, true)) {
                    continue;
                }
                try {
                    $there = $exists($connections->forRegion($row->region_id, $service), $row);
                } catch (Throwable $exception) {
                    report($exception);

                    continue;
                }
                if ($there) {
                    if ($row->missing_since !== null) {
                        $row->forceFill(['missing_since' => null])->save();
                    }
                } elseif ($row->missing_since === null) {
                    $row->forceFill(['missing_since' => now()])->save();
                } elseif ($row->missing_since->lte(now()->subMinutes(self::GRACE_MINUTES))) {
                    $markGone($row);
                    $gone[] = class_basename($row).' '.$row->name;
                }
            }
        };

        $check(Machine::query()->whereIn('status', ['running', 'stopped'])->whereNull('pending_operation')->whereNotNull('provider_vm_id')->get(), 'virtual_machines',
            function (CloudProvider $cloud, Machine $m): bool {
                $vm = $cloud->virtualMachine((string) $m->provider_vm_id);

                return $vm !== null && ! in_array($vm->state, ['Destroyed', 'Expunging'], true);
            },
            fn (Machine $m) => app(Machines::class)->markGone($m));
        $check(Volume::query()->where('kind', 'data')->whereIn('status', ['available', 'attached'])->whereNull('pending_operation')->whereNotNull('provider_volume_id')->get(), 'volumes',
            fn (CloudProvider $cloud, Volume $v): bool => $cloud->volume((string) $v->provider_volume_id) !== null,
            fn (Volume $v) => app(Volumes::class)->markGone($v));
        $check(Network::query()->whereIn('status', ['allocated', 'implemented'])->whereIn('kind', ['isolated', 'l2', 'vpc_tier'])->whereNull('pending_operation')
            ->where('provider_network_id', 'not like', Networks::PENDING.'%')->get(), 'isolated_networks',
            fn (CloudProvider $cloud, Network $n): bool => $cloud->network($n->provider_network_id) !== null,
            fn (Network $n) => app(Networks::class)->markGone($n));
        $check(Vpc::query()->where('status', 'ready')->whereNull('pending_operation')->get(), 'vpc',
            fn (CloudProvider $cloud, Vpc $v): bool => $cloud->vpc($v->provider_vpc_id) !== null,
            fn (Vpc $v) => app(Vpcs::class)->markGone($v));

        if ($gone !== []) {
            $staff = Staff::query()->where('is_active', true)->whereIn('role', [StaffRole::Admin->value, StaffRole::Operations->value])->get();
            Notification::send($staff, new StaffAlert(count($gone).' resource(s) no longer in the cloud',
                'Missing for over an hour, so marked gone and no longer billed: '.implode(', ', array_slice($gone, 0, 20)).'.', ConnectionResource::getUrl('index', panel: 'admin'), 'warning'));
        }
        $this->info(count($gone).' resource(s) marked gone.');

        return self::SUCCESS;
    }
}
