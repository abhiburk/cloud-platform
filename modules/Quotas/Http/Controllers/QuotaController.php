<?php

declare(strict_types=1);

namespace Modules\Quotas\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Domain\Project;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Quotas\Application\QuotaRequests;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaRequest;
use Modules\Quotas\Http\Requests\ProjectQuotasRequest;
use Modules\Quotas\Http\Requests\QuotaRequestRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The organization's limits and use, a project's own caps, and requests for more (docs/QUOTAS.md). */
final class QuotaController
{
    public function __construct(private Quotas $quotas, private QuotaRequests $requests) {}

    /**
     * Every resource: use and limit in total, regions with limits of their own; the tier; requests for more.
     *
     * @response array{data: array{tier: array{code: string, name: string}, resources: list<array{key: string, label: string, unit: string, group: string, used: int, limit: int|null, source: string|null, regions: list<array{region_id: string, region: string, used: int, limit: int, source: string}>}>, requests: list<array<string, mixed>>}}
     */
    public function show(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $tier = $this->quotas->tier($organization->id);

        return new JsonResponse(['data' => [
            'tier' => ['code' => $tier->code, 'name' => $tier->name],
            'resources' => array_map(fn (array $r): array => array_diff_key($r, ['project' => true]), $this->quotas->usage($organization->id)),
            'requests' => QuotaRequest::query()->where('organization_id', $organization->id)->latest()->orderByDesc('id')->limit(20)->get()->map(fn (QuotaRequest $r): array => self::requestJson($r))->all(),
        ]]);
    }

    /**
     * A project's use and own caps, with the organization's limits.
     *
     * @response array{data: list<array{key: string, label: string, unit: string, group: string, used: int, limit: int|null, project: array{used: int, limit: int|null}}>}
     */
    public function project(Request $request, Organization $organization, string $project): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->find($request, $organization, $project);

        return new JsonResponse(['data' => array_map(fn (array $r): array => array_diff_key($r, ['regions' => true, 'source' => true]), $this->quotas->usage($organization->id, $found->id))]);
    }

    /** Sets a project's own caps (owner and admins, so a member can't raise the project they work in). */
    public function updateProject(ProjectQuotasRequest $request, Organization $organization, string $project): JsonResponse
    {
        $this->authorize($request, $organization, Permission::UpdateOrganization);
        $found = $this->find($request, $organization, $project);
        $this->quotas->setProjectLimits($found->id, $request->limits());

        return $this->project($request, $organization, $found->id);
    }

    /** Asks for a higher limit (owner and admins); staff decide in the admin. */
    public function storeRequest(QuotaRequestRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::UpdateOrganization);
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }
        $made = $this->requests->request($organization, $user, $request->string('resource')->toString(), $request->input('region_id'),
            $request->integer('requested_limit'), $request->string('reason')->toString());

        return new JsonResponse(['data' => self::requestJson($made)], 201);
    }

    public function withdrawRequest(Request $request, Organization $organization, string $quotaRequest): JsonResponse
    {
        $this->authorize($request, $organization, Permission::UpdateOrganization);
        $found = QuotaRequest::query()->where('organization_id', $organization->id)->whereKey($quotaRequest)->first() ?? throw new NotFoundHttpException;
        $this->requests->withdraw($found);

        return new JsonResponse(['data' => self::requestJson($found->refresh())]);
    }

    /** @return array<string, mixed> */
    private static function requestJson(QuotaRequest $r): array
    {
        return ['id' => $r->id, 'resource' => $r->resource, 'region_id' => $r->region_id, 'current_limit' => $r->current_limit, 'requested_limit' => $r->requested_limit,
            'reason' => $r->reason, 'status' => $r->status, 'decision_note' => $r->decision_note, 'decided_at' => $r->decided_at?->toIso8601ZuluString(),
            'created_at' => $r->created_at->toIso8601ZuluString()];
    }

    private function find(Request $request, Organization $organization, string $id): Project
    {
        $found = Project::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $found->id);

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
