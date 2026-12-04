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
use Modules\Organizations\Domain\Organization;
use Throwable;

/**
 * Machine schedules (as CloudStack's VM schedules): start, stop, force stop or reboot when a cron expression matches in a
 * time zone, from an optional start to an optional end. Run by the portal each minute (platform:machines:schedules)
 * through the machine's own actions, so its state and billing rules hold: a start waits for an account ready for
 * service. A run that can't act (already stopped, busy) is recorded and skipped.
 */
final readonly class MachineSchedules
{
    public const int MAX_PER_MACHINE = 10;

    public function __construct(private Machines $machines) {}

    /** @param  array{action: string, cron: string, timezone: string, starts_at: ?CarbonImmutable, ends_at: ?CarbonImmutable, enabled: bool, description: ?string}  $data */
    public function create(Machine $machine, array $data, User $user): MachineSchedule
    {
        if (in_array($machine->status, [MachineStatus::Destroyed, MachineStatus::Destroying, MachineStatus::Failed], true)) {
            throw ValidationException::withMessages(['action' => 'This machine is gone.']);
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
        if ($data['ends_at'] !== null && $data['starts_at'] !== null && $data['ends_at']->lte($data['starts_at'])) {
            throw ValidationException::withMessages(['ends_at' => 'The end comes after the start.']);
        }
        $schedule->fill($data);
        $schedule->next_run_at = $schedule->enabled ? self::next($schedule, CarbonImmutable::now()) : null;
        if ($schedule->enabled && $schedule->next_run_at === null) {
            throw ValidationException::withMessages(['ends_at' => 'It would never run: the end is before its next time.']);
        }
        $schedule->save();

        return $schedule;
    }

    /** Runs the schedules due now; each one's next time follows. Returns how many ran. */
    public function runDue(): int
    {
        $now = CarbonImmutable::now();
        $due = MachineSchedule::query()->with('machine')->where('enabled', true)->where('next_run_at', '<=', $now)->limit(200)->get();
        foreach ($due as $schedule) {
            $result = $this->run($schedule);
            $next = self::next($schedule, $now);
            $schedule->forceFill(['last_run_at' => $now, 'last_result' => mb_substr($result, 0, 300), 'next_run_at' => $next, 'enabled' => $next !== null])->save();
        }

        return $due->count();
    }

    /** The next time it runs after a moment, or null when its end has passed. */
    public static function next(MachineSchedule $schedule, CarbonImmutable $after): ?CarbonImmutable
    {
        $from = $schedule->starts_at !== null && $schedule->starts_at->gt($after) ? $schedule->starts_at->subSecond() : $after;
        $next = CarbonImmutable::instance((new CronExpression($schedule->cron))->getNextRunDate($from->setTimezone($schedule->timezone), 0, false, $schedule->timezone))->utc();

        return $schedule->ends_at !== null && $next->gt($schedule->ends_at) ? null : $next;
    }

    private function run(MachineSchedule $schedule): string
    {
        $machine = $schedule->machine;
        if ($schedule->action === 'start') {
            $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->first();
            if (Organization::query()->find($machine->organization_id)?->isClosing() || $profile === null || ! $profile->ready_for_service
                || $profile->suspended_at !== null || $profile->restricted_at !== null) {
                return 'Not started: the account is not ready for service.';
            }
        }
        $wanted = match ($schedule->action) {
            'start' => MachineStatus::Stopped, default => MachineStatus::Running
        };
        if ($machine->status !== $wanted) {
            return "Skipped: the machine was {$machine->status->value}.";
        }
        try {
            $this->machines->act($machine, $schedule->action, null);
            MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'schedule', 'outcome' => 'succeeded', 'message' => MachineSchedule::ACTIONS[$schedule->action].' (scheduled)']);

            return 'Done: '.MachineSchedule::ACTIONS[$schedule->action].'.';
        } catch (Throwable $exception) {
            report($exception);

            return 'Failed: '.$exception->getMessage();
        }
    }
}
