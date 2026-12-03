<?php

declare(strict_types=1);

namespace Modules\Marketplace\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Marketplace\Application\AccountServices;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The organization's account services (docs/ADDONS.md §2). What is on offer, with prices, is in the catalog
 * (`GET /organizations/{org}/catalog`, `services`).
 */
final class ServiceController
{
    public function __construct(private AccountServices $services) {}

    /** The services the organization has or is waiting for (newest first; ended ones of the last 90 days too). */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);
        $list = ServiceSubscription::query()->with('extra')->where('organization_id', $organization->id)
            ->where(fn ($q) => $q->whereIn('status', ['pending', 'active'])->orWhere('ended_at', '>=', now()->subDays(90)))->latest()->get();

        return new JsonResponse(['data' => array_values($list->map(fn (ServiceSubscription $s): array => AccountServices::json($s))->all())]);
    }

    /** Subscribes (needs a ready billing account): monthly or yearly, charged upfront; another plan of its group ends. */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        $request->validate(['code' => ['required', 'string', 'max:60'], 'billing_cycle' => ['required', 'in:monthly,annual']]);
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }
        $subscription = $this->services->subscribe($organization, $request->string('code')->toString(), $request->string('billing_cycle')->toString(), $user);

        return new JsonResponse(['data' => AccountServices::json($subscription)], 201);
    }

    /** Ends a service now; CloudBill credits the unused part of its period. */
    public function destroy(Request $request, Organization $organization, string $service): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        $found = ServiceSubscription::query()->where('organization_id', $organization->id)->findOrFail($service);

        return new JsonResponse(['data' => AccountServices::json($this->services->cancel($found))]);
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
