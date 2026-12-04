<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Compute\Application\MachineSchedules;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineSchedule;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A machine's schedules (docs/MACHINES.md, schedules). */
final readonly class MachineScheduleController
{
    public function __construct(private MachineSchedules $schedules) {}

    public function index(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $machine = $this->machine($request, $organization, $virtualMachine);

        return new JsonResponse(['data' => array_values(MachineSchedule::query()->where('machine_id', $machine->id)->orderBy('created_at')->orderBy('id')->get()->map(self::json(...))->all()),
            'meta' => ['actions' => MachineSchedule::ACTIONS]]);
    }

    public function store(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;

        return new JsonResponse(['data' => self::json($this->schedules->create($this->machine($request, $organization, $virtualMachine), $this->input($request), $user))], 201);
    }

    public function update(Request $request, Organization $organization, string $virtualMachine, string $schedule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->schedules->save($this->find($request, $organization, $virtualMachine, $schedule), $this->input($request)))]);
    }

    public function destroy(Request $request, Organization $organization, string $virtualMachine, string $schedule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $virtualMachine, $schedule);
        $found->delete();
        MachineEvent::record($found->machine_id, 'schedule_remove', 'succeeded', MachineSchedule::ACTIONS[$found->action]." · {$found->cron}");

        return new JsonResponse(null, 204);
    }

    /** @return array{action: string, cron: string, timezone: string, starts_at: ?CarbonImmutable, ends_at: ?CarbonImmutable, enabled: bool, description: ?string} */
    private function input(Request $request): array
    {
        $request->validate([
            /** start, stop, force_stop or reboot. */
            'action' => ['required', Rule::in(array_keys(MachineSchedule::ACTIONS))],
            /** When, as a cron expression (minute hour day-of-month month day-of-week), e.g. "0 20 * * 1-5" for 20:00 on weekdays. */
            'cron' => ['required', 'string', 'max:100', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! CronExpression::isValidExpression($value) || count(preg_split('/\s+/', trim($value)) ?: []) !== 5) {
                    $fail('Use five fields: minute hour day-of-month month day-of-week, like 0 20 * * 1-5.');
                }
            }],
            'timezone' => ['required', 'timezone:all_with_bc'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'enabled' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);

        return ['action' => $request->string('action')->toString(), 'cron' => trim($request->string('cron')->toString()), 'timezone' => $request->string('timezone')->toString(),
            'starts_at' => $request->filled('starts_at') ? CarbonImmutable::parse($request->string('starts_at')->toString())->utc() : null,
            'ends_at' => $request->filled('ends_at') ? CarbonImmutable::parse($request->string('ends_at')->toString())->utc() : null,
            'enabled' => $request->boolean('enabled', true), 'description' => $request->filled('description') ? $request->string('description')->toString() : null];
    }

    /** @return array<string, mixed> */
    private static function json(MachineSchedule $s): array
    {
        return ['object' => 'machine_schedule', 'id' => $s->id, 'action' => $s->action, 'action_label' => MachineSchedule::ACTIONS[$s->action], 'cron' => $s->cron,
            'timezone' => $s->timezone, 'starts_at' => $s->starts_at?->toIso8601ZuluString(), 'ends_at' => $s->ends_at?->toIso8601ZuluString(), 'enabled' => $s->enabled,
            'description' => $s->description, 'next_run_at' => $s->next_run_at?->toIso8601ZuluString(), 'last_run_at' => $s->last_run_at?->toIso8601ZuluString(), 'last_result' => $s->last_result];
    }

    private function machine(Request $request, Organization $organization, string $id): Machine
    {
        $machine = Machine::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $machine->project_id);

        return $machine;
    }

    private function find(Request $request, Organization $organization, string $machine, string $id): MachineSchedule
    {
        return MachineSchedule::query()->where('machine_id', $this->machine($request, $organization, $machine)->id)->find($id) ?? throw new NotFoundHttpException;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
