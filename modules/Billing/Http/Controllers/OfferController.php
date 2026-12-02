<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Coupons;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Coupons, discounts and promotional credits (docs/OPEN_ITEMS.md #9). CloudBill keeps and applies them (before tax, on
 * invoices); staff create them there. The portal's key can only redeem a coupon and read this account's (coupons:redeem,
 * account_discounts:read). Seeing needs `billing.view`; redeeming `billing.manage`.
 */
final readonly class OfferController
{
    public function __construct(private CloudBillClient $cloudBill, private Coupons $coupons) {}

    /** The account's discounts (newest first, with their terms) and promotional credits. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);
        $profile = BillingProfile::for($organization);
        if (! $profile->isSetUp()) {
            return new JsonResponse(['data' => ['discounts' => [], 'credits' => []]]);
        }
        $account = (string) $profile->cloudbill_billing_account_id;

        return new JsonResponse(['data' => [
            'discounts' => array_reverse($this->cloudBill->get("billing-accounts/{$account}/discounts")['data'] ?? []),
            'credits' => array_reverse($this->cloudBill->get("billing-accounts/{$account}/promotional-credits")['data'] ?? []),
        ]]);
    }

    /** Redeems a coupon code on the account: its discount applies from the next invoice. */
    public function redeem(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        $code = trim((string) $request->validate(['code' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/']])['code']);
        $profile = BillingProfile::for($organization);
        if (! $profile->isSetUp()) {
            throw new ConflictHttpException('Set up billing details first.');
        }
        $application = $this->coupons->redeem($profile, $code);

        return new JsonResponse(['data' => $application], 201);
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
