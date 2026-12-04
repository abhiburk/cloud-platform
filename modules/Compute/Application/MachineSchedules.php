<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineSchedule;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Organizations\Domain\Organization;
use Throwable;

/**
 * Machine schedules, kept in the cloud (CloudStack's VM schedules run them): start, stop, force stop or reboot when a
 * cron expression matches in a time zone, from an optional start to an optional end. The portal follows what they do
 * (followState: a machine's real state, read for machines with schedules) and holds start schedules off while the
 * account isn't ready for service (closing, restricted, suspended), so nothing is started then.
 */
final readonly class MachineSchedules
{
    public const int MAX_PER_MACHINE = 10;

    private const array CLOUD_ACTIONS = ['start' => 'START', 'stop' => 'STOP', 'force_stop' => 'FORCE_STOP', 'reboot' => 'REBOOT'];

    public function __construct(private Connections $connections) {}

    /** @param  array{action: string, cron: string, timezone: string, starts_at: ?CarbonImmutable, ends_at: ?CarbonImmutable, enabled: bool, description: ?string}  $data */
    public function create(Machine $machine, array $data, User $user): MachineSchedule
    {
        if ($machine->provider_vm_id === null || in_array($machine->status, [MachineStatus::Destroyed, MachineStatus::Destroying, MachineStatus::Failed, MachineStatus::Provisioning], true)) {
            throw ValidationException::withMessages(['action' => 'Schedules are for machines that are running or stopped.']);
        }
        if (MachineSchedule::query()->where('machine_id', $machine->id)->count() >= self::MAX_PER_MACHINE) {
            throw ValidationException::withMessages(['action' => 'A machine has at most '.self::MAX_PER_MACHINE.' schedules.']);
        }
        $schedule = $this->save(new MachineSchedule(['machine_id' => $machine->id, 'created_by' => $user->id]), $data);
        MachineEvent::record($machine->id, 'schedule_add', 'succeeded', MachineSchedule::ACTIONS[$schedule->action]." · {$schedule->cron} ({$schedule->timezone})", $user->id);

        return $schedule;
    }

    /** @param  array{action: string, cron: string, timezone: string, starts_at: ?CarbonImmutable, ends_at: ?CarbonImmutable, enabled: bool, description: ?string}  $data */
    public function save(MachineSchedule $schedule, array $data): MachineSchedule
    {
        if ($data['ends_at'] !== null && $data['ends_at']->lte($data['starts_at'] ?? CarbonImmutable::now())) {
            throw ValidationException::withMessages(['ends_at' => 'The end comes after the start (and after now).']);
        }
        $machine = $schedule->machine ?? Machine::query()->findOrFail($schedule->machine_id);
        $actionChanged = $schedule->exists && $schedule->action !== $data['action'];
        $schedule->fill($data);
        $schedule->next_run_at = $schedule->enabled ? self::next($schedule, CarbonImmutable::now()) : null;
        $enabled = $schedule->enabled && ! ($schedule->held = $schedule->action === 'start' && ! self::ready($machine->organization_id));
        $cloud = $this->connections->forRegion($machine->region_id);
        $args = [self::CLOUD_ACTIONS[$schedule->action], $schedule->cron, $schedule->timezone, self::cloudTime($schedule->starts_at, $schedule->timezone, true),
            self::cloudTime($schedule->ends_at, $schedule->timezone), $enabled, $schedule->description];
        try {
            // CloudStack keeps a schedule's action: another action is another schedule there.
            if ($schedule->provider_schedule_id !== null && $actionChanged) {
                $cloud->deleteVmSchedule((string) $machine->provider_vm_id, $schedule->provider_schedule_id);
                $schedule->provider_schedule_id = null;
            }
            if ($schedule->provider_schedule_id === null) {
                $schedule->provider_schedule_id = $cloud->createVmSchedule((string) $machine->provider_vm_id, ...$args);
            } else {
                $cloud->updateVmSchedule((string) $machine->provider_vm_id, $schedule->provider_schedule_id, ...$args);
            }
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['cron' => $error->getMessage()]);
        }
        $schedule->save();

        return $schedule;
    }

    public function delete(MachineSchedule $schedule): void
    {
        $machine = $schedule->machine;
        if ($schedule->provider_schedule_id !== null && $machine->provider_vm_id !== null) {
            try {
                $this->connections->forRegion($machine->region_id)->deleteVmSchedule($machine->provider_vm_id, $schedule->provider_schedule_id);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['action' => $error->getMessage()]);
            }
        }
        $schedule->delete();
        MachineEvent::record($machine->id, 'schedule_remove', 'succeeded', MachineSchedule::ACTIONS[$schedule->action]." · {$schedule->cron}");
    }

    /**
     * Keeps the portal in step with what schedules did (platform:machines:sync): a machine with schedules that the cloud
     * now has running or stopped takes that state, in its activity; and start schedules are held off (or let go again)
     * as the account's readiness changes. Returns how many machines changed state.
     */
    public function follow(): int
    {
        $changed = 0;
        $machines = Machine::query()->whereIn('id', MachineSchedule::query()->where('enabled', true)->select('machine_id'))
            ->whereIn('status', [MachineStatus::Running->value, MachineStatus::Stopped->value])->whereNull('pending_operation')->whereNotNull('provider_vm_id')->limit(500)->get();
        foreach ($machines as $machine) {
            try {
                $state = $this->connections->forRegion($machine->region_id)->virtualMachine((string) $machine->provider_vm_id)?->state;
                $now = match ($state) {
                    'Running' => MachineStatus::Running, 'Stopped' => MachineStatus::Stopped, default => null
                };
                if ($now !== null && $now !== $machine->status) {
                    $machine->forceFill(['status' => $now, ...($now === MachineStatus::Running ? ['running_since' => $machine->running_since ?? now()] : [])])->save();
                    MachineEvent::record($machine->id, $now === MachineStatus::Running ? 'start' : 'stop', 'succeeded', 'By a schedule', '');
                    $changed++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        foreach (MachineSchedule::query()->with('machine')->where('action', 'start')->where('enabled', true)->get() as $schedule) {
            $hold = ! self::ready($schedule->machine->organization_id);
            if ($hold !== $schedule->held) {
                try {
                    $schedule->held = $hold;
                    $this->save($schedule, $schedule->only(['action', 'cron', 'timezone', 'starts_at', 'ends_at', 'enabled', 'description']));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        return $changed;
    }

    /** The next time it runs after a moment (shown; the cloud runs it), or null when its end has passed. */
    public static function next(MachineSchedule $schedule, CarbonImmutable $after): ?CarbonImmutable
    {
        $from = $schedule->starts_at !== null && $schedule->starts_at->gt($after) ? $schedule->starts_at->subSecond() : $after;
        $next = CarbonImmutable::instance((new CronExpression($schedule->cron))->getNextRunDate($from->setTimezone($schedule->timezone), 0, false, $schedule->timezone))->utc();

        return $schedule->ends_at !== null && $next->gt($schedule->ends_at) ? null : $next;
    }

    /** A moment as CloudStack takes it: "Y-m-d H:i:s" in the schedule's zone; a start is never in the past (CloudStack refuses it). */
    private static function cloudTime(?CarbonImmutable $at, string $timezone, bool $start = false): ?string
    {
        $soon = CarbonImmutable::now()->addMinute();
        $at = $start ? ($at === null || $at->lt($soon) ? $soon : $at) : $at;

        return $at?->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    private static function ready(string $organizationId): bool
    {
        $profile = BillingProfile::query()->where('organization_id', $organizationId)->first();

        return $profile !== null && $profile->ready_for_service && $profile->suspended_at === null && $profile->restricted_at === null
            && ! (Organization::query()->find($organizationId)?->isClosing() ?? false);
    }
}
