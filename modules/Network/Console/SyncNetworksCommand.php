<?php

declare(strict_types=1);

namespace Modules\Network\Console;

use Illuminate\Console\Command;
use Modules\Network\Application\EgressRules;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Application\NetworkAcls;
use Modules\Network\Application\Networks;
use Modules\Network\Application\PrivateGateways;
use Modules\Network\Application\PublicIps;
use Modules\Network\Application\RemoteAccessVpns;
use Modules\Network\Application\SecurityGroups;
use Modules\Network\Application\Vpcs;
use Modules\Network\Application\Vpns;
use Modules\Network\Domain\Network;
use Throwable;

/** Every minute: notices networks implemented by a machine or deleted, and finishes open CloudBill calls. */
final class SyncNetworksCommand extends Command
{
    protected $signature = 'platform:networks:sync';

    protected $description = 'Follow network state and finish open CloudBill registrations and terminations';

    public function handle(Networks $networks, Vpcs $vpcs): int
    {
        $open = Network::query()->where(fn ($q) => $q->whereIn('status', ['allocated', 'deleting'])
            ->orWhere(fn ($q) => $q->whereNotNull('implemented_at')->whereNull('billed_at')->whereNotNull('price_reference'))
            ->orWhere(fn ($q) => $q->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->limit(500)->get();
        foreach ($open as $network) {
            try {
                $networks->refresh($network);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $switched = $networks->runBillingSwitches();   // billing changes scheduled for the end of a term
        $vpcCount = $vpcs->syncAll();
        $ipCount = app(PublicIps::class)->settleAll() + app(LoadBalancers::class)->settleAll() + app(NetworkAcls::class)->settleAll() + app(Vpns::class)->settleAll() + app(PrivateGateways::class)->settleAll() + app(RemoteAccessVpns::class)->settleAll() + app(EgressRules::class)->settleAll() + app(SecurityGroups::class)->settleAll();
        $this->info("Checked {$open->count()} networks, {$vpcCount} VPCs and {$ipCount} public IPs; {$switched} billing changes made.");

        return self::SUCCESS;
    }
}
