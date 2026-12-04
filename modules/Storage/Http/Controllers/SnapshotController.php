<?php

declare(strict_types=1);

namespace Modules\Storage\Http\Controllers;

use App\Http\FilteredPage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Storage\Application\DiskTemplates;
use Modules\Storage\Application\Snapshots;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Snapshots of volumes and of machines (docs/OPEN_ITEMS.md #8b): one list per kind (`kind`, optionally of one volume or
 * machine, `q` searching names), take one, revert to one, delete one.
 */
final readonly class SnapshotController
{
    public function __construct(private Snapshots $snapshots, private Prices $prices) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['kind' => ['required', 'in:volume,machine'], 'volume_id' => ['nullable', 'uuid'], 'virtual_machine_id' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:60'], 'project_id' => ['nullable', 'uuid']]);
        $q = $request->string('q')->trim()->toString();
        $allowed = Membership::of($request, $organization)->projectIds();
        $query = Snapshot::query()->where('organization_id', $organization->id)->where('kind', $request->string('kind')->toString())->where('status', '!=', 'deleted')
            ->with(['volume', 'machine'])
            ->when($allowed !== null, fn ($b) => $b->whereIn('project_id', $allowed ?? []))
            ->when($request->filled('project_id'), fn ($b) => $b->where('project_id', $request->string('project_id')->toString()))
            ->when($request->filled('volume_id'), fn ($b) => $b->where('volume_id', $request->string('volume_id')->toString()))
            ->when($request->filled('virtual_machine_id'), fn ($b) => $b->where('machine_id', $request->string('virtual_machine_id')->toString()))
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->orWhereHas('volume', fn ($v) => $v->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%'))
                ->orWhereHas('machine', fn ($m) => $m->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%'))))
            ->latest()->orderByDesc('id');
        $page = FilteredPage::of($request, $query, [
            'ready' => fn ($b) => $b->where('status', 'ready'),
            'busy' => fn ($b) => $b->whereNotNull('pending_operation'),
            'failed' => fn ($b) => $b->where('status', 'failed'),
        ]);
        $list = $page->items->map(fn (Snapshot $s): Snapshot => $s->pending_operation === null ? $s : $this->snapshots->refresh($s));
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $unit = $profile?->isSetUp() ? $this->snapshots->price($profile, 1) : null;

        return new JsonResponse(['data' => array_values($list->map(self::json(...))->all()), 'meta' => [...$page->meta, 'max' => Snapshots::MAX_PER_VOLUME,
            'offered' => $unit !== null, 'per_gb' => $unit === null ? null : ($this->prices->quote($profile, ['s' => $unit])['s'] ?? null)]]);
    }

    /** Take a snapshot of a volume (`volume_id`) or of a machine's disks (`virtual_machine_id`). */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $data = $request->validate(['name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/'],
            'volume_id' => ['required_without:virtual_machine_id', 'prohibits:virtual_machine_id', 'nullable', 'uuid'],
            'virtual_machine_id' => ['required_without:volume_id', 'nullable', 'uuid', Rule::prohibitedIf($request->filled('volume_id'))],
            /** A machine's memory too (running machines): reverting resumes it running. */
            'snapshot_memory' => ['sometimes', 'boolean', Rule::prohibitedIf($request->filled('volume_id'))]]);
        $user = $request->user() instanceof User ? $request->user() : throw new \LogicException;
        $name = trim((string) $data['name']);
        $snapshot = $request->filled('volume_id')
            ? $this->snapshots->create($organization, $this->volume($organization, $request->string('volume_id')->toString()), $user, $name)
            : $this->snapshots->createForMachine($organization, $this->machine($organization, $request->string('virtual_machine_id')->toString()), $user, $name, $request->boolean('snapshot_memory'));

        return new JsonResponse(['data' => self::json($snapshot->load(['volume', 'machine']))], 201);
    }

    /** Puts the volume, or the machine's disks, back as they were when the snapshot was taken. */
    public function revert(Request $request, Organization $organization, string $snapshot): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->snapshots->revert($this->find($organization, $snapshot))->load(['volume', 'machine']))]);
    }

    /** A template of the organization's own from a boot disk's snapshot (docs/IMAGES.md). */
    public function toTemplate(Request $request, Organization $organization, string $snapshot): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $data = $request->validate(DiskTemplates::rules());
        $found = Snapshot::query()->where('organization_id', $organization->id)->find($snapshot) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $found->project_id);
        $user = $request->user() instanceof User ? $request->user() : throw new \LogicException;
        $image = app(DiskTemplates::class)->fromSnapshot($organization, $found, $user, DiskTemplates::input($data));

        return new JsonResponse(['data' => ['object' => 'private_image', 'id' => $image->id, 'name' => $image->name, 'status' => $image->status]], 201);
    }

    /** A new volume from a volume snapshot: its size, storage class, region and project; billed as a new volume. */
    public function toVolume(Request $request, Organization $organization, string $snapshot): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'billing_cycle' => ['sometimes', BillingCycle::rule()],
            'paid_monthly' => ['sometimes', 'boolean'],
        ], ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like data-restored.']);
        $found = Snapshot::query()->where('organization_id', $organization->id)->find($snapshot) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $found->project_id);
        $user = $request->user() instanceof User ? $request->user() : throw new \LogicException;
        $volume = app(Volumes::class)->create($organization, $user, ['name' => $request->string('name')->toString(), 'region_id' => '', 'size_gb' => 0,
            'billing_cycle' => $request->string('billing_cycle', 'hourly')->toString(), 'paid_monthly' => $request->boolean('paid_monthly'), 'virtual_machine_id' => null, 'project_id' => ''], from: $found);

        return new JsonResponse(['data' => VolumeController::json($volume->load(['region', 'machine', 'storageClass', 'project']))], 201);
    }

    public function destroy(Request $request, Organization $organization, string $snapshot): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->snapshots->delete($this->find($organization, $snapshot))->load(['volume', 'machine']))]);
    }

    /** @return array<string, mixed> */
    private static function json(Snapshot $s): array
    {
        $subject = $s->kind === 'machine' ? $s->machine : $s->volume;

        return ['object' => 'snapshot', 'id' => $s->id, 'kind' => $s->kind, 'name' => $s->name, 'size_gb' => $s->size_gb, 'with_memory' => $s->with_memory, 'status' => $s->status,
            'of' => $subject === null ? null : ['id' => $subject->id, 'name' => $subject->name, 'status' => $subject->status->value, 'region_id' => $subject->region_id,
                /** A volume's storage class (a new volume from the snapshot takes it). */
                'storage_class_id' => $subject instanceof Volume ? $subject->storage_class_id : null,
                /** A volume's kind: a boot disk's snapshot can become a template. */
                'disk' => $subject instanceof Volume ? $subject->kind : null],
            'busy' => $s->pending_operation !== null, 'failure_message' => $s->failure_message, 'ready_at' => $s->ready_at?->toIso8601ZuluString(),
            'created_at' => $s->created_at->toIso8601ZuluString()];
    }

    private function volume(Organization $organization, string $id): Volume
    {
        $found = Volume::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->project_id);

        return $found;
    }

    private function machine(Organization $organization, string $id): Machine
    {
        $found = Machine::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->project_id);

        return $found;
    }

    private function find(Organization $organization, string $id): Snapshot
    {
        $found = Snapshot::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->project_id);

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
