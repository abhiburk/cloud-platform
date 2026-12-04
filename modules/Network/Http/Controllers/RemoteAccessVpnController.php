<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Region;
use Modules\Network\Application\RemoteAccessVpns;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\RemoteAccessVpn;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpnUser;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Remote access VPN on networks and VPCs, and the organization's VPN users (docs/NETWORKING.md). */
final class RemoteAccessVpnController
{
    public function __construct(private RemoteAccessVpns $vpns) {}

    /** A network's remote access VPN (or null), whether it can have one, and what one costs. */
    public function ofNetwork(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return $this->state($request, $organization, $this->network($request, $organization, $network));
    }

    public function ofVpc(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        return $this->state($request, $organization, $this->vpc($request, $organization, $vpc));
    }

    public function enableOnNetwork(Request $request, Organization $organization, string $network): JsonResponse
    {
        return $this->enable($request, $organization, fn () => $this->network($request, $organization, $network));
    }

    public function enableOnVpc(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        return $this->enable($request, $organization, fn () => $this->vpc($request, $organization, $vpc));
    }

    public function destroy(Request $request, Organization $organization, string $remoteAccessVpn): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $vpn = RemoteAccessVpn::query()->with(['network', 'vpc'])->where('organization_id', $organization->id)->find($remoteAccessVpn) ?? throw new NotFoundHttpException;
        $vpn->network !== null ? $this->network($request, $organization, $vpn->network->id) : $this->vpc($request, $organization, (string) $vpn->vpc_id);

        return new JsonResponse(['data' => self::vpn($this->vpns->disable($vpn), true)]);
    }

    /** Every remote access VPN of the organization, with where it runs (the VPN users page). */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $this->authorize($request, $organization, Permission::ViewResources);
        $allowed = $member->projectIds();
        $vpns = RemoteAccessVpn::query()->with(['network.region', 'vpc.region'])->where('organization_id', $organization->id)->whereIn('status', ['creating', 'ready', 'deleting'])
            ->where(fn ($q) => $q->when($allowed !== null, fn ($a) => $a->whereHas('network', fn ($n) => $n->whereIn('project_id', $allowed ?? []))->orWhereHas('vpc', fn ($v) => $v->whereIn('project_id', $allowed ?? []))))
            ->orderBy('created_at')->get()->map(fn (RemoteAccessVpn $v): RemoteAccessVpn => $this->vpns->settle($v))->filter(fn (RemoteAccessVpn $v): bool => $v->status !== 'deleted');
        $secrets = $member->can(Permission::ManageResources);

        return new JsonResponse(['data' => array_values($vpns->map(fn (RemoteAccessVpn $v): array => [...self::vpn($v, $secrets),
            'on' => $v->vpc !== null ? ['kind' => 'vpc', 'id' => $v->vpc->id, 'name' => $v->vpc->name, 'region' => $v->vpc->region->name]
                : ['kind' => 'network', 'id' => (string) $v->network?->id, 'name' => (string) $v->network?->name, 'region' => (string) $v->network?->region->name]])->all()),
            'meta' => ['offered' => RemoteAccessVpns::offered()]]);
    }

    public function users(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $users = VpnUser::query()->where('organization_id', $organization->id)->whereIn('status', ['adding', 'active', 'removing', 'failed'])->orderBy('username')->get()
            ->map(fn (VpnUser $u): VpnUser => $this->vpns->settleUser($u))->filter(fn (VpnUser $u): bool => $u->status !== 'removed');

        return new JsonResponse(['data' => array_values($users->map(self::user(...))->all())]);
    }

    public function storeUser(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'region_id' => ['required', 'uuid'],
            /** Letters, numbers, dots, dashes and underscores. */
            'username' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            /** At least 8 characters; CloudStack keeps it, the portal never does. */
            'password' => ['required', 'string', 'min:8', 'max:64', 'not_regex:/["\s]/'],
        ], ['username.regex' => 'Use letters, numbers, dots, dashes and underscores.', 'password.not_regex' => 'The password can\'t contain spaces or double quotes.']);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException('Choose one of the offered regions.');

        return new JsonResponse(['data' => self::user($this->vpns->addUser($organization, $region, $request->string('username')->toString(), $request->string('password')->toString(), $user))], 201);
    }

    public function destroyUser(Request $request, Organization $organization, string $vpnUser): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = VpnUser::query()->where('organization_id', $organization->id)->find($vpnUser) ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => self::user($this->vpns->removeUser($found))]);
    }

    /** @param  callable(): (Network|Vpc)  $owner */
    private function enable(Request $request, Organization $organization, callable $owner): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** Addresses given to clients, like 10.1.2.1-10.1.2.8; CloudStack picks one when left out. */
            'ip_range' => ['nullable', 'string', 'max:31', 'regex:/^(\d{1,3}\.){3}\d{1,3}-(\d{1,3}\.){3}\d{1,3}$/'],
        ], ['ip_range.regex' => 'Use a range like 10.1.2.1-10.1.2.8.']);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $vpn = $this->vpns->enable($owner(), $user, $request->filled('ip_range') ? $request->string('ip_range')->toString() : null);

        return new JsonResponse(['data' => self::vpn($vpn, true)], 201);
    }

    private function state(Request $request, Organization $organization, Network|Vpc $owner): JsonResponse
    {
        $vpn = $this->vpns->of($owner);
        $price = RemoteAccessVpns::price();
        $quote = null;
        $profile = $price === null ? null : BillingProfile::query()->where('organization_id', $organization->id)->first();
        if ($price !== null && $profile !== null) {
            try {
                $quote = app(Prices::class)->quote($profile, ['v' => $price])['v'] ?? null;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return new JsonResponse(['data' => ['object' => 'remote_access_vpn_state', 'offered' => RemoteAccessVpns::offered(),
            /** false: made before the organization had its own cloud account; its VPN users can't reach it */
            'available' => $owner->provider_account !== null && $owner->provider_project === null,
            /** why not, when not available */
            'unavailable_reason' => match (true) {
                $owner->provider_project !== null => 'It is in its project\'s own cloud project, and VPN users belong to your organization\'s account, so they can\'t reach it.',
                $owner->provider_account === null => 'Made before your organization had its own cloud account, so your VPN users can\'t reach it. Use a network or VPC made since.',
                default => null,
            },
            'vpn' => $vpn === null || $vpn->status === 'deleted' ? null : self::vpn($vpn, Membership::of($request, $organization)->can(Permission::ManageResources)),
            'billed' => $price !== null, 'price' => $quote]]);
    }

    /** @return array<string, mixed> the pre-shared key only for members who manage resources */
    private static function vpn(RemoteAccessVpn $v, bool $secrets): array
    {
        return ['object' => 'remote_access_vpn', 'id' => $v->id, 'status' => $v->status, 'busy' => $v->provider_job_id !== null, 'public_ip' => $v->public_ip, 'ip_range' => $v->ip_range,
            'preshared_key' => $secrets ? $v->preshared_key : null, 'failure_message' => $v->failure_message, 'billed' => $v->price_reference !== null];
    }

    /** @return array<string, mixed> */
    private static function user(VpnUser $u): array
    {
        return ['object' => 'vpn_user', 'id' => $u->id, 'region_id' => $u->region_id, 'username' => $u->username, 'status' => $u->status, 'busy' => $u->provider_job_id !== null,
            'failure_message' => $u->failure_message, 'created_at' => $u->created_at->toIso8601ZuluString()];
    }

    private function network(Request $request, Organization $organization, string $id): Network
    {
        $network = Network::query()->where('organization_id', $organization->id)->where('status', '!=', 'deleted')->find($id) ?? throw new NotFoundHttpException;
        $this->project($request, $organization, $network->project_id);

        return $network;
    }

    private function vpc(Request $request, Organization $organization, string $id): Vpc
    {
        $vpc = Vpc::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $this->project($request, $organization, $vpc->project_id);

        return $vpc;
    }

    private function project(Request $request, Organization $organization, string $projectId): void
    {
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($projectId, $allowed, true)) {
            throw new NotFoundHttpException;
        }
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
