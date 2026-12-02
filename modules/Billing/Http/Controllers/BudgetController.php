<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The organization's monthly budget (CloudBill keeps it and raises the alerts): billing members hear at 50 %, 80 % and
 * 100 % (or the shares chosen) of it, once a month each. Seeing needs `billing.view`; changing `billing.manage`.
 */
final readonly class BudgetController
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** The budget (`amount` null when none), the shares that alert, and this month's spend so far, before tax. */
    public function show(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => $this->cloudBill->get("billing-accounts/{$this->account($organization)}/budget")['data'] ?? null]);
    }

    /** Sets the monthly budget (`amount`, in the account's currency) and the alerting shares in percent (50, 80, 100), or removes it (`amount: null`). */
    public function update(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        $request->validate(['amount' => ['present', 'nullable', 'numeric', 'gt:0', 'max:9999999999', 'regex:/^\d+(\.\d{1,2})?$/D'],
            'thresholds' => ['sometimes', 'array', 'min:1', 'max:3'], 'thresholds.*' => ['integer', 'in:50,80,100']]);
        $amount = $request->input('amount');
        $shares = array_map(static fn (int $p): string => rtrim(rtrim(number_format($p / 100, 2, '.', ''), '0'), '.'), array_values(array_unique(array_map('intval', (array) $request->input('thresholds', [50, 80, 100])))));

        return new JsonResponse(['data' => $this->cloudBill->put("billing-accounts/{$this->account($organization)}/budget",
            $amount === null ? ['amount' => null] : ['amount' => (string) $amount, 'thresholds' => $shares])['data'] ?? null]);
    }

    private function account(Organization $organization): string
    {
        $profile = BillingProfile::for($organization);

        return $profile->isSetUp() ? (string) $profile->cloudbill_billing_account_id : throw new ConflictHttpException('Set up billing details first.');
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
