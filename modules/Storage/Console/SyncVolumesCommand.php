<?php

declare(strict_types=1);

namespace Modules\Storage\Console;

use Illuminate\Console\Command;
use Modules\Catalog\Application\PrivateImages;
use Modules\Storage\Application\Snapshots;
use Modules\Storage\Application\SnapshotSchedules;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Throwable;

/** Every minute: settles volume jobs and finishes CloudBill registrations or terminations a failed call left open. */
final class SyncVolumesCommand extends Command
{
    protected $signature = 'platform:volumes:sync';

    protected $description = 'Settle volume jobs and finish open CloudBill registrations and terminations';

    public function handle(Volumes $volumes): int
    {
        $open = Volume::query()->where(fn ($q) => $q->whereNotNull('pending_operation')
            ->orWhere(fn ($q) => $q->whereNotNull('ready_at')->whereNull('billed_at'))
            ->orWhere(fn ($q) => $q->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at'))
            ->orWhere(fn ($q) => $q->whereNotNull('billed_size_gb')->whereColumn('billed_size_gb', '!=', 'size_gb')))->limit(500)->get();
        foreach ($open as $volume) {
            try {
                $volumes->refresh($volume);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        app(SnapshotSchedules::class)->collectAll();
        app(PrivateImages::class)->settleAll();   // customers' templates and ISOs: ready, gone, billed   // recurring snapshots CloudStack took (or rotated out)
        $snapshots = Snapshot::query()->where(fn ($q) => $q->whereNotNull('pending_operation')
            ->orWhere(fn ($q) => $q->whereNotNull('ready_at')->whereNull('billed_at'))
            ->orWhere(fn ($q) => $q->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->limit(500)->get();
        foreach ($snapshots as $snapshot) {
            try {
                app(Snapshots::class)->refresh($snapshot);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $switched = $volumes->runBillingSwitches();   // billing changes scheduled for the end of a term
        $this->info("Checked {$open->count()} volumes; {$switched} billing changes made.");

        return self::SUCCESS;
    }
}
