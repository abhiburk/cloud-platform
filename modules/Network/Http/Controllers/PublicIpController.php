<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Network\Application\PublicIps;
use Modules\Network\Domain\FirewallRule;
use Modules\Network\Domain\PublicIp;
use Modules\Network\Http\Requests\FirewallRuleRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A machine's public IP and the firewall rules letting traffic in (docs/NETWORKING.md, N2). */
final class PublicIpController
{
    public function __construct(private PublicIps $ips) {}

    /** The public IP: its address, the machine it points at, and its firewall rules. */
    public function show(Request $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => self::json($this->ips->settle($this->find($request, $organization, $publicIp)))]);
    }

    /** Let inbound traffic through: TCP/UDP ports or ICMP, from some ranges (anywhere when left out). */
    public function storeRule(FirewallRuleRequest $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $rule = $this->ips->addRule($this->find($request, $organization, $publicIp), $request->rule(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::rule($rule)], 201);
    }

    public function destroyRule(Request $request, Organization $organization, string $firewallRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = FirewallRule::query()->where('organization_id', $organization->id)->find($firewallRule) ?? throw new NotFoundHttpException;
        $this->find($request, $organization, $rule->public_ip_id);   // the member may see its machine

        return new JsonResponse(['data' => self::rule($this->ips->deleteRule($rule))]);
    }

    /** @return array<string, mixed> */
    private static function json(PublicIp $ip): array
    {
        return ['object' => 'public_ip', 'id' => $ip->id, 'address' => $ip->address, 'status' => $ip->status, 'busy' => $ip->pending_operation !== null || $ip->status === 'acquiring',
            'failure_message' => $ip->failure_message, 'virtual_machine_id' => $ip->machine_id, 'network_id' => $ip->network_id,
            'firewall_rules' => array_values($ip->firewallRules()->where('status', '!=', 'deleted')->orderBy('created_at')->get()->map(self::rule(...))->all())];
    }

    /** @return array<string, mixed> */
    private static function rule(FirewallRule $r): array
    {
        return ['object' => 'firewall_rule', 'id' => $r->id, 'protocol' => $r->protocol, 'start_port' => $r->start_port, 'end_port' => $r->end_port, 'cidrs' => $r->cidrs,
            'status' => $r->status, 'busy' => in_array($r->status, ['adding', 'deleting'], true), 'failure_message' => $r->failure_message, 'created_at' => $r->created_at->toIso8601ZuluString()];
    }

    private function find(Request $request, Organization $organization, string $id): PublicIp
    {
        $ip = PublicIp::query()->with('network')->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($ip->network->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $ip;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
