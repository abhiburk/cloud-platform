<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Subscriptions;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** What the organization has bought and is billed for now. Seeing needs `billing.view`. */
final readonly class SubscriptionController
{
    public function __construct(private Subscriptions $subscriptions) {}

    /** Every machine, volume, network and plan billed now: how it is billed, its term and renewal, and what it has run up since the last invoice, before tax. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        if (! Membership::of($request, $organization)->can(Permission::ViewBilling)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
        $profile = BillingProfile::for($organization);
        if (! $profile->isSetUp()) {
            throw new ConflictHttpException('Set up billing details first.');
        }

        return new JsonResponse(['data' => $this->subscriptions->of($profile)]);
    }
}
