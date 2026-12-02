<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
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
    /** CloudBill's refusals, in the customer's words. */
    private const array REFUSALS = [
        'coupon_invalid' => "That code isn't valid. Check it and try again.",
        'coupon_not_yet_valid' => "That code can't be used yet.",
        'coupon_expired' => 'That code has expired.',
        'coupon_exhausted' => 'That code has been used up.',
        'coupon_limit_reached' => "You've already used that code.",
        'coupon_currency_unsupported' => "That code doesn't apply to your account's currency.",
    ];

    public function __construct(private CloudBillClient $cloudBill) {}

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
        $account = $profile->isSetUp() ? (string) $profile->cloudbill_billing_account_id : throw new ConflictHttpException('Set up billing details first.');
        try {
            // A new key per attempt: CloudBill locks the coupon and enforces its limits; the button can't double-submit.
            $application = $this->cloudBill->post("billing-accounts/{$account}/coupons", ['code' => $code], 'coupon-'.Str::uuid7()->toString())['data'] ?? [];
        } catch (CloudBillException $exception) {
            if (isset(self::REFUSALS[$exception->errorCode])) {
                throw ValidationException::withMessages(['code' => self::REFUSALS[$exception->errorCode]]);
            }
            throw $exception;
        }

        return new JsonResponse(['data' => $application], 201);
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
