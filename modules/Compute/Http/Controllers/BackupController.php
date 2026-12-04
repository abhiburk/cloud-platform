<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\BillingProfile;
use Modules\Compute\Application\MachineBackups;
use Modules\Compute\Domain\Backup;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A machine's backups (docs/ADMIN_PLAN.md S4.5): its plan, the plans on offer, and its backups, billed per GB. */
final class BackupController
{
    public function __construct(private MachineBackups $backups) {}

    /** Every backup of the organization's machines (the ones the member may see), newest first, with its machine. */
    public function all(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $this->authorize($request, $organization, Permission::ViewResources);
        $allowed = $member->projectIds();
        $list = Backup::query()->with('machine')->where('organization_id', $organization->id)->where('status', '!=', 'deleted')
            ->whereHas('machine', fn ($q) => $q->when($allowed !== null, fn ($m) => $m->whereIn('project_id', $allowed ?? [])))->orderByDesc('taken_at')->limit(500)->get();

        return new JsonResponse(['data' => array_values($list->map(fn (Backup $b): array => [...self::backup($b),
            'machine' => ['id' => $b->machine->id, 'name' => $b->machine->name, 'status' => $b->machine->status->value, 'region_id' => $b->machine->region_id, 'project_id' => $b->machine->project_id]])->all())]);
    }

    /** The disks a backup holds: each can be restored as a new volume. */
    public function disks(Request $request, Organization $organization, string $backup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => $this->backups->disks($this->find($organization, $backup))]);
    }

    /** One disk of the backup as a new volume attached to a machine (billed as a volume from then). */
    public function restoreVolume(Request $request, Organization $organization, string $backup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['volume_id' => ['required', 'string', 'max:100'], 'virtual_machine_id' => ['required', 'uuid']]);

        return new JsonResponse(['data' => self::backup($this->backups->restoreVolume($this->find($organization, $backup), $request->string('volume_id')->toString(),
            $this->machine($organization, $request->string('virtual_machine_id')->toString())))]);
    }

    /** The machine's backup plan and status, the plans offered in its region, and its backups (newest first). */
    public function index(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $machine = $this->backups->settle($this->machine($organization, $virtualMachine));

        return new JsonResponse(['data' => $this->json($machine)]);
    }

    /** Turn backups on with a plan offered in the machine's region. */
    public function enable(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['backup_plan_id' => ['required', 'uuid']]);

        return new JsonResponse(['data' => $this->json($this->backups->enable($this->machine($organization, $virtualMachine), $request->string('backup_plan_id')->toString()))]);
    }

    /** Turn backups off: the machine's backups are deleted and their charges stop. */
    public function disable(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => $this->json($this->backups->disable($this->machine($organization, $virtualMachine)))]);
    }

    /** Take a backup now (besides the plan's schedule). */
    public function store(Request $request, Organization $organization, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => $this->json($this->backups->backUpNow($this->machine($organization, $virtualMachine)))], 202);
    }

    /** Restore the machine's disks from the backup (the machine stopped). */
    public function restore(Request $request, Organization $organization, string $backup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::backup($this->backups->restore($this->find($organization, $backup)))]);
    }

    public function destroy(Request $request, Organization $organization, string $backup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::backup($this->backups->delete($this->find($organization, $backup)))]);
    }

    /** @return array<string, mixed> */
    private function json(Machine $m): array
    {
        $m->loadMissing('size');
        $list = Backup::query()->where('machine_id', $m->id)->where('status', '!=', 'deleted')->orderByDesc('taken_at')->get();

        return ['object' => 'machine_backups', 'status' => $m->backup_status ?? 'off', 'busy' => $m->backup_job_id !== null || $list->contains(fn (Backup $b): bool => $b->provider_job_id !== null),
            'failure_message' => $m->backup_failure, 'plan_id' => $m->backup_plan_id,
            'plans' => $this->backups->plans($m->region_id, BillingProfile::query()->where('organization_id', $m->organization_id)->first()),
            // A backup is about the size of the machine's disks: the summary's estimate per backup.
            'disk_gb' => ($m->boot_disk_gb ?? (int) $m->size->disk_gb)
                + (int) DB::table('volumes')->where('machine_id', $m->id)->where('kind', 'data')->whereNotIn('status', ['deleted', 'failed'])->sum('size_gb'),
            'backups' => array_values($list->map(self::backup(...))->all())];
    }

    /** @return array<string, mixed> */
    private static function backup(Backup $b): array
    {
        return ['object' => 'backup', 'id' => $b->id, 'size_gb' => $b->size_gb, 'status' => $b->status, 'taken_at' => $b->taken_at->toIso8601ZuluString(), 'failure_message' => $b->failure_message];
    }

    private function machine(Organization $organization, string $id): Machine
    {
        $machine = Machine::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $machine->project_id);

        return $machine;
    }

    private function find(Organization $organization, string $id): Backup
    {
        $backup = Backup::query()->with('machine')->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $backup->machine->project_id);

        return $backup;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
