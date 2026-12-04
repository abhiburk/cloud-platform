<?php

declare(strict_types=1);

namespace Modules\Storage\Application;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Domain\BillingProfile;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\SnapshotSchedule;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Recurring snapshots of a volume (CloudStack's snapshot policies; docs/VOLUMES.md). CloudStack takes them on its own
 * schedule and drops the oldest past `keep`; the portal collects them (on reading the volume's schedules and every minute
 * in platform:volumes:sync) as snapshots of their own, billed per GB-hour like manual ones, and ends those CloudStack
 * removed.
 */
final readonly class SnapshotSchedules
{
    public const int MAX_KEEP = 8;

    public function __construct(private Connections $connections, private Snapshots $snapshots, private Ordering $ordering) {}

    /** @param  array{interval: 'hourly'|'daily'|'weekly'|'monthly', minute: int, hour: int|null, day: int|null, timezone: string, keep: int}  $input */
    public function create(Volume $volume, array $input, User $user): SnapshotSchedule
    {
        if (! in_array($volume->status, [VolumeStatus::Available, VolumeStatus::Attached], true) || $volume->provider_volume_id === null) {
            throw new ConflictHttpException("This volume is {$volume->status->value}; schedule snapshots once it is available or attached.");
        }
        // Each snapshot is billed: the account must be able to pay for one now.
        $profile = BillingProfile::query()->where('organization_id', $volume->organization_id)->firstOrFail();
        $price = $this->snapshots->price($profile, $volume->size_gb) ?? throw ValidationException::withMessages(['interval' => 'Snapshots are not offered right now.']);
        $this->ordering->check($profile, [$price], null);

        return DB::transaction(function () use ($volume, $input, $user): SnapshotSchedule {
            Volume::query()->whereKey($volume->id)->lockForUpdate()->first();
            if (SnapshotSchedule::query()->where('volume_id', $volume->id)->where('status', 'active')->where('interval', $input['interval'])->exists()) {
                throw ValidationException::withMessages(['interval' => "This volume already has a schedule taking snapshots {$input['interval']}: delete it to change it."]);
            }
            $schedule = new SnapshotSchedule(['organization_id' => $volume->organization_id, 'volume_id' => $volume->id, 'status' => 'active', 'created_by' => $user->id,
                'interval' => $input['interval'], 'minute' => $input['minute'], 'hour' => $input['interval'] === 'hourly' ? null : $input['hour'],
                'day' => in_array($input['interval'], ['weekly', 'monthly'], true) ? $input['day'] : null, 'timezone' => $input['timezone'], 'keep' => $input['keep']]);
            try {
                $schedule->provider_policy_id = $this->connections->forRegion($volume->region_id, 'volumes')
                    ->createSnapshotPolicy((string) $volume->provider_volume_id, $schedule->interval, $schedule->cloudSchedule(), $schedule->timezone, $schedule->keep);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['interval' => $error->getMessage()]);
            }
            $schedule->save();

            return $schedule;
        });
    }

    /** Stops the schedule; the snapshots it took stay (and are billed) until deleted. */
    public function delete(SnapshotSchedule $schedule): void
    {
        $this->collect($schedule);
        try {
            $this->connections->forRegion($schedule->volume->region_id, 'volumes')->deleteSnapshotPolicy($schedule->provider_policy_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $schedule->forceFill(['status' => 'deleted'])->save();
    }

    /** Records the snapshots CloudStack took for the volume's schedules, and ends those it removed. */
    public function collect(SnapshotSchedule $schedule): void
    {
        $volume = $schedule->volume;
        if ($volume->provider_volume_id === null || in_array($volume->status, [VolumeStatus::Deleted, VolumeStatus::Failed], true)) {
            $schedule->forceFill(['status' => 'deleted'])->save();   // CloudStack drops a deleted volume's policies

            return;
        }
        $taken = collect($this->connections->forRegion($volume->region_id, 'volumes')->recurringSnapshots($volume->provider_volume_id))->keyBy('id');
        $known = Snapshot::query()->where('volume_id', $volume->id)->whereNotNull('schedule_id')->get()->keyBy('provider_snapshot_id');
        $profile = BillingProfile::query()->where('organization_id', $volume->organization_id)->firstOrFail();
        foreach ($taken as $id => $cloud) {
            if ($known->has($id)) {
                continue;
            }
            $price = $this->snapshots->price($profile, $cloud->sizeGb ?: $volume->size_gb);
            if ($price === null) {
                continue;   // shortcut: snapshots no longer priced: not recorded (nor billed) until staff price them again
            }
            $at = $cloud->createdAt === null ? now() : CarbonImmutable::parse($cloud->createdAt);
            $snapshot = Snapshot::query()->create(['organization_id' => $volume->organization_id, 'project_id' => $volume->project_id, 'kind' => 'volume', 'volume_id' => $volume->id,
                'schedule_id' => $schedule->id, 'name' => mb_substr($cloud->name ?: "{$volume->name}-{$schedule->interval}", 0, 255), 'size_gb' => $cloud->sizeGb ?: $volume->size_gb,
                'status' => 'ready', 'provider_snapshot_id' => $id, 'price_reference' => $price->toArray(), 'ready_at' => $at]);
            $this->snapshots->refresh($snapshot);   // registers it with CloudBill
        }
        // Rotated out by CloudStack (past `keep`): ended here too, so their billing stops.
        foreach ($known as $id => $snapshot) {
            if ($snapshot->status === 'ready' && ! $taken->has($id)) {
                $snapshot->forceFill(['status' => 'deleted', 'removed_at' => now()])->save();
                $this->snapshots->refresh($snapshot);
            }
        }
    }

    public function collectAll(): int
    {
        $schedules = SnapshotSchedule::query()->with('volume')->where('status', 'active')->limit(500)->get();
        foreach ($schedules as $schedule) {
            try {
                $this->collect($schedule);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $schedules->count();
    }
}
