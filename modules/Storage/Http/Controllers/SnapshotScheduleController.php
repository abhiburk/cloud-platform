<?php

declare(strict_types=1);

namespace Modules\Storage\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Storage\Application\SnapshotSchedules;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\SnapshotSchedule;
use Modules\Storage\Domain\Volume;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A volume's recurring snapshots (docs/VOLUMES.md): its schedules, add one, delete one. */
final readonly class SnapshotScheduleController
{
    public function __construct(private SnapshotSchedules $schedules) {}

    public function index(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->volume($request, $organization, $volume);
        $list = SnapshotSchedule::query()->with('volume')->where('volume_id', $found->id)->where('status', 'active')->orderBy('created_at')->get();
        $list->each(fn (SnapshotSchedule $s) => $this->schedules->collect($s));

        return new JsonResponse(['data' => array_values($list->where('status', 'active')->map(self::json(...))->all())]);
    }

    public function store(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'interval' => ['required', 'in:hourly,daily,weekly,monthly'],
            'minute' => ['required', 'integer', 'between:0,59'],
            'hour' => ['required_unless:interval,hourly', 'nullable', 'integer', 'between:0,23'],
            /** Weekly: 1 (Sunday) to 7 (Saturday). Monthly: 1 to 28. */
            'day' => ['required_if:interval,weekly,monthly', 'nullable', 'integer', 'between:1,'.($request->input('interval') === 'weekly' ? 7 : 28)],
            'timezone' => ['required', 'timezone:all_with_bc'],
            /** How many of its snapshots to keep: the oldest goes past it. */
            'keep' => ['required', 'integer', 'between:1,'.SnapshotSchedules::MAX_KEEP],
        ]);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        /** @var 'hourly'|'daily'|'weekly'|'monthly' $interval */
        $interval = $request->string('interval')->toString();
        $schedule = $this->schedules->create($this->volume($request, $organization, $volume), ['interval' => $interval, 'minute' => $request->integer('minute'),
            'hour' => $request->filled('hour') ? $request->integer('hour') : null, 'day' => $request->filled('day') ? $request->integer('day') : null,
            'timezone' => $request->string('timezone')->toString(), 'keep' => $request->integer('keep')], $user);

        return new JsonResponse(['data' => self::json($schedule)], 201);
    }

    public function destroy(Request $request, Organization $organization, string $snapshotSchedule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $schedule = SnapshotSchedule::query()->with('volume')->where('organization_id', $organization->id)->where('status', 'active')->find($snapshotSchedule) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $schedule->volume->project_id);
        $this->schedules->delete($schedule);

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> */
    private static function json(SnapshotSchedule $s): array
    {
        return ['object' => 'snapshot_schedule', 'id' => $s->id, 'volume_id' => $s->volume_id, 'interval' => $s->interval, 'minute' => $s->minute, 'hour' => $s->hour, 'day' => $s->day,
            'timezone' => $s->timezone, 'keep' => $s->keep, 'snapshots' => Snapshot::query()->where('schedule_id', $s->id)->where('status', 'ready')->count(),
            'created_at' => $s->created_at->toIso8601ZuluString()];
    }

    private function volume(Request $request, Organization $organization, string $id): Volume
    {
        $found = Volume::query()->where('organization_id', $organization->id)->where('kind', 'data')->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $found->project_id);

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
