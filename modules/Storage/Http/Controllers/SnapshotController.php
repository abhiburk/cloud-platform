<?php

declare(strict_types=1);

namespace Modules\Storage\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Storage\Application\Snapshots;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A volume's snapshots (docs/OPEN_ITEMS.md #8b): list and take them under the volume; revert to or delete one. */
final readonly class SnapshotController
{
    public function __construct(private Snapshots $snapshots, private Prices $prices) {}

    /** The volume's snapshots, newest first, and what one costs per hour at the volume's size (before tax). */
    public function index(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->volume($organization, $volume);
        $list = Snapshot::query()->where('volume_id', $found->id)->where('status', '!=', 'deleted')->latest()->orderByDesc('id')->get()
            ->map(fn (Snapshot $s): Snapshot => $s->pending_operation === null ? $s : $this->snapshots->refresh($s));
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $price = $profile?->isSetUp() ? $this->snapshots->price($profile, $found->size_gb) : null;

        return new JsonResponse(['data' => array_values($list->map(self::json(...))->all()), 'meta' => ['max' => Snapshots::MAX_PER_VOLUME, 'offered' => $price !== null,
            'hourly' => $price === null ? null : ($this->prices->quote($profile, ['s' => $price])['s'] ?? null)]]);
    }

    public function store(Request $request, Organization $organization, string $volume): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $name = (string) $request->validate(['name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/']])['name'];
        $user = $request->user();
        $snapshot = $this->snapshots->create($organization, $this->volume($organization, $volume), $user instanceof User ? $user : throw new \LogicException, trim($name));

        return new JsonResponse(['data' => self::json($snapshot)], 201);
    }

    /** Puts the volume back as it was when the snapshot was taken. */
    public function revert(Request $request, Organization $organization, string $snapshot): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->snapshots->revert($this->find($organization, $snapshot)))]);
    }

    public function destroy(Request $request, Organization $organization, string $snapshot): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->snapshots->delete($this->find($organization, $snapshot)))]);
    }

    /** @return array<string, mixed> */
    private static function json(Snapshot $s): array
    {
        return ['object' => 'snapshot', 'id' => $s->id, 'volume_id' => $s->volume_id, 'name' => $s->name, 'size_gb' => $s->size_gb, 'status' => $s->status,
            'busy' => $s->pending_operation !== null, 'failure_message' => $s->failure_message, 'ready_at' => $s->ready_at?->toIso8601ZuluString(),
            'created_at' => $s->created_at->toIso8601ZuluString()];
    }

    private function volume(Organization $organization, string $id): Volume
    {
        $found = Volume::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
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
