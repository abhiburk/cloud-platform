<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Network\Application\NetworkAcls;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclRule;
use Modules\Network\Http\Requests\NetworkAclRuleRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A VPC tier's network ACL (docs/NETWORKING.md, VPCs). */
final class NetworkAclController
{
    public function __construct(private NetworkAcls $acls) {}

    /** The tier's ACL: default (everything allowed) until its first rule; then only what its rules allow. */
    public function index(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $tier = $this->acls->settle($this->tier($request, $organization, $network));

        return new JsonResponse(['data' => self::json($tier)]);
    }

    public function store(NetworkAclRuleRequest $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $rule = $this->acls->addRule($this->tier($request, $organization, $network), $request->rule(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::rule($rule)], 201);
    }

    public function destroy(Request $request, Organization $organization, string $networkAclRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = NetworkAclRule::query()->with('network')->where('organization_id', $organization->id)->find($networkAclRule) ?? throw new NotFoundHttpException;
        $this->tier($request, $organization, $rule->network_id);

        return new JsonResponse(['data' => self::rule($this->acls->deleteRule($rule))]);
    }

    /** @return array<string, mixed> */
    private static function json(Network $tier): array
    {
        $rules = NetworkAclRule::query()->where('network_id', $tier->id)->where('status', '!=', 'deleted')->orderBy('number')->get();

        return ['object' => 'network_acl', 'network_id' => $tier->id, 'mode' => $tier->acl_state === null ? 'allow_all' : 'rules',
            'busy' => $tier->acl_job_id !== null || $rules->contains(fn (NetworkAclRule $r): bool => in_array($r->status, ['waiting', 'adding', 'deleting'], true)),
            'rules' => array_values($rules->map(self::rule(...))->all())];
    }

    /** @return array<string, mixed> */
    private static function rule(NetworkAclRule $r): array
    {
        return ['object' => 'network_acl_rule', 'id' => $r->id, 'number' => $r->number, 'protocol' => $r->protocol, 'start_port' => $r->start_port, 'end_port' => $r->end_port,
            'cidrs' => $r->cidrs, 'action' => $r->action, 'direction' => $r->direction, 'status' => $r->status, 'failure_message' => $r->failure_message];
    }

    private function tier(Request $request, Organization $organization, string $id): Network
    {
        $tier = Network::query()->where('organization_id', $organization->id)->whereNotNull('vpc_id')->where('status', '!=', 'deleted')->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($tier->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $tier;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
