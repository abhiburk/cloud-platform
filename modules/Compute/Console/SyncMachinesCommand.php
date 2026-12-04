<?php

declare(strict_types=1);

namespace Modules\Compute\Console;

use Illuminate\Console\Command;
use Modules\Compute\Application\AffinityGroups;
use Modules\Compute\Application\MachineAddons;
use Modules\Compute\Application\MachineBackups;
use Modules\Compute\Application\Machines;
use Modules\Compute\Application\MachineSchedules;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Throwable;

/**
 * Every minute: settles machines with a provider job in flight and finishes CloudBill registrations or terminations
 * a failed call left open, so nothing waits for someone to open the page.
 */
final class SyncMachinesCommand extends Command
{
    protected $signature = 'platform:machines:sync';

    protected $description = 'Settle machine jobs and finish open CloudBill registrations and terminations';

    public function handle(Machines $machines, MachineAddons $addons): int
    {
        $open = Machine::query()->where(fn ($q) => $q->whereNotNull('pending_operation')->orWhereNotNull('pending_billing_change')
            ->orWhere(fn ($q) => $q->whereNotNull('running_since')->whereNull('billed_at'))
            ->orWhere(fn ($q) => $q->where('status', 'destroyed')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->limit(500)->get();
        foreach ($open as $machine) {
            try {
                $machines->refresh($machine);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        // Add-ons with a CloudBill call still open (docs/ADDONS.md).
        $openAddons = MachineAddons::open(MachineAddon::query())->with(['machine', 'extra'])->limit(500)->get();
        foreach ($openAddons as $addon) {
            $addons->sync($addon);
        }
        $backups = app(MachineBackups::class)->settleAll();   // scheduled backups found and billed
        app(AffinityGroups::class)->settleAll();
        app(MachineSchedules::class)->follow();   // what schedules did in the cloud; start schedules held while an account can't start anything
        $this->info("Checked {$open->count()} machines, {$openAddons->count()} add-ons and backups of {$backups} machines.");

        return self::SUCCESS;
    }
}
