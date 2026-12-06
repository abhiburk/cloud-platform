<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAlertIncident;
use Modules\Compute\Domain\MachineAlertRule;
use Modules\Compute\Domain\MachineStatus;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Permission;
use Throwable;

/**
 * Alerts on machines' metrics (docs/MACHINE_ALERTS.md), checked after every reading (platform:machines:metrics, every
 * 5 minutes). A rule fires when every reading in its window is above its threshold, once; it resolves when the latest
 * reading is at or below it, with a recovery notice. Members who manage the machine's project are told by email and
 * in their inbox.
 */
final readonly class MachineAlerts
{
    private const int SAMPLE_MINUTES = 5;

    public function __construct(private Notifier $notifier) {}

    /** @param  array{metric: string, threshold: float|int|string, duration_minutes: int, is_enabled?: bool}  $input */
    public function save(Machine $machine, array $input, ?User $user, ?MachineAlertRule $rule = null): MachineAlertRule
    {
        if (! isset(MachineAlertRule::METRICS[$input['metric']])) {
            throw ValidationException::withMessages(['metric' => 'Choose CPU, memory, boot disk or outbound traffic.']);
        }
        $threshold = (float) $input['threshold'];
        $percent = $input['metric'] !== 'network_out';
        if ($threshold <= 0 || ($percent && $threshold >= 100) || $threshold > 100000) {
            throw ValidationException::withMessages(['threshold' => $percent ? 'Choose a percentage between 1 and 99.' : 'Choose a positive number of Mbps.']);
        }
        if (! in_array((int) $input['duration_minutes'], MachineAlertRule::DURATIONS, true)) {
            throw ValidationException::withMessages(['duration_minutes' => 'Choose 5, 10, 15, 30 or 60 minutes.']);
        }
        if ($input['metric'] === 'disk' && ! $machine->boot_disk_gb) {
            throw ValidationException::withMessages(['metric' => 'This machine\'s disk comes with its plan: its use can\'t be watched as a percentage.']);
        }
        if ($rule === null && MachineAlertRule::query()->where('machine_id', $machine->id)->count() >= MachineAlertRule::MAX_PER_MACHINE) {
            throw ValidationException::withMessages(['metric' => 'A machine has up to '.MachineAlertRule::MAX_PER_MACHINE.' alerts.']);
        }

        return DB::transaction(function () use ($machine, $input, $user, $rule, $threshold): MachineAlertRule {
            $rule ??= new MachineAlertRule(['organization_id' => $machine->organization_id, 'machine_id' => $machine->id, 'created_by' => $user?->id]);
            if ($rule->exists && $rule->state === 'firing') {
                $this->close($rule, 'rule_changed');   // a changed rule starts afresh
            }
            $rule->fill(['metric' => $input['metric'], 'threshold' => (string) $threshold, 'duration_minutes' => (int) $input['duration_minutes'],
                'is_enabled' => (bool) ($input['is_enabled'] ?? true), 'state' => 'ok'])->save();

            return $rule;
        });
    }

    public function delete(MachineAlertRule $rule): void
    {
        $rule->delete();
    }

    /** @return int rules looked at */
    public function evaluateAll(): int
    {
        $rules = MachineAlertRule::query()->with('machine')->where('is_enabled', true)->get();
        foreach ($rules as $rule) {
            try {
                $this->evaluate($rule);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $rules->count();
    }

    public function evaluate(MachineAlertRule $rule): void
    {
        $machine = $rule->machine;
        if ($machine->status !== MachineStatus::Running) {
            if ($rule->state === 'firing') {
                $this->close($rule, 'machine_stopped');   // quietly: no readings while it is off
            }

            return;
        }
        $readings = DB::table('machine_metrics')->where('machine_id', $machine->id)->where('sampled_at', '>', now()->subMinutes($rule->duration_minutes)->subSeconds(30))
            ->orderBy('sampled_at')->get()->map(fn (\stdClass $r): ?float => $this->value($rule->metric, $r, $machine))->filter(static fn (?float $v): bool => $v !== null)->values();
        if ($readings->isEmpty()) {
            return;
        }
        $threshold = (float) $rule->threshold;
        $latest = (float) $readings->last();
        if ($rule->state === 'ok') {
            // Every reading in the window above it, and enough of them to cover the window.
            $needed = max(1, intdiv($rule->duration_minutes, self::SAMPLE_MINUTES));
            if ($readings->count() >= $needed && $readings->every(static fn (float $v): bool => $v > $threshold)) {
                MachineAlertIncident::query()->create(['rule_id' => $rule->id, 'machine_id' => $machine->id, 'started_at' => now(), 'peak' => (string) $readings->max()]);
                $rule->forceFill(['state' => 'firing'])->save();
                $this->tell($rule, true, $latest);
            }

            return;
        }
        $incident = $rule->incidents()->whereNull('resolved_at')->latest('started_at')->first();
        if ($incident !== null && $latest > (float) $incident->peak) {
            $incident->forceFill(['peak' => (string) $latest])->save();
        }
        if ($latest <= $threshold) {
            $this->close($rule, 'recovered');
            $this->tell($rule, false, $latest);
        }
    }

    /** A reading of the rule's metric: %, or Mbps for outbound traffic; null when the cloud didn't report it. */
    public function value(string $metric, \stdClass $reading, Machine $machine): ?float
    {
        return match ($metric) {
            'cpu' => (float) $reading->cpu_percent,
            'memory' => (int) $reading->memory_total_mb > 0 ? round((int) $reading->memory_used_mb / (int) $reading->memory_total_mb * 100, 2) : null,
            'disk' => $reading->boot_disk_used_gb !== null && $machine->boot_disk_gb ? round((float) $reading->boot_disk_used_gb / $machine->boot_disk_gb * 100, 2) : null,
            'network_out' => $reading->net_out_kbps !== null ? round((float) $reading->net_out_kbps / 1000, 2) : null,
            default => null,
        };
    }

    private function close(MachineAlertRule $rule, string $resolution): void
    {
        $rule->incidents()->whereNull('resolved_at')->update(['resolved_at' => now(), 'resolution' => $resolution]);
        $rule->forceFill(['state' => 'ok'])->save();
    }

    /** Email and inbox to the members who manage the machine's project. */
    private function tell(MachineAlertRule $rule, bool $firing, float $value): void
    {
        $machine = $rule->machine;
        $people = Member::query()->with('user')->where('organization_id', $machine->organization_id)->get()
            ->filter(static fn (Member $m): bool => $m->role->can(Permission::ManageResources) && $m->canUseProject($machine->project_id))
            ->map(static fn (Member $m): User => $m->user)->values();
        if ($people->isEmpty()) {
            return;
        }
        [$label, $unit] = MachineAlertRule::METRICS[$rule->metric];
        $now = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.')." {$unit}";   // number_format always has a point
        $name = $machine->display_name ?? $machine->name;
        $vars = ['machine' => $name, 'alert' => $rule->describe(), 'value' => $now, 'metric' => $label];
        $message = $firing
            ? new PortalMessage(Category::Resources, "{$name}: {$label} is high", "{$rule->describe()} (now {$now}).", "/virtual-machines/{$machine->id}/metrics", 'warning',
                $machine->organization_id, template: 'machine.alert_firing', vars: $vars)
            : new PortalMessage(Category::Resources, "{$name}: {$label} is back to normal", "{$label} is {$now}, at or below the alert's threshold.", "/virtual-machines/{$machine->id}/metrics", 'success',
                $machine->organization_id, template: 'machine.alert_resolved', vars: $vars);
        foreach ($people as $person) {
            $this->notifier->toUser($person, $message);   // each person's preferences choose email and/or inbox
        }
    }
}
