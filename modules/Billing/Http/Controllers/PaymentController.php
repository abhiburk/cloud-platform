<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Payments;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Payments and wallet history (`billing.view`). */
final readonly class PaymentController
{
    public function __construct(private Payments $payments) {}

    /** Newest first, 10 a page; `q`: part of the payment's reference, or its exact amount; `cursor` from `next_cursor`. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:64'], 'status' => ['nullable', 'in:succeeded,open,failed,refunded']]);
        $page = $this->payments->list($this->profile($request, $organization), $this->cursor($request), $request->string('q')->trim()->toString() ?: null,
            $request->string('status')->toString() ?: null);

        return new JsonResponse(['data' => $page['data'], 'next_cursor' => $page['next_cursor']]);
    }

    /** Paid this month, the last payment, failures in the last 30 days and refunds (the page's totals). */
    public function summary(Request $request, Organization $organization): JsonResponse
    {
        $request->validate(['timezone' => ['nullable', 'timezone:all_with_bc']]);

        return new JsonResponse(['data' => $this->payments->summary($this->profile($request, $organization), $request->string('timezone')->toString() ?: 'UTC')]);
    }

    /** Every wallet movement (top-ups, hourly charges, give-backs, refunds, adjustments), newest first, with the balance after it. */
    public function walletTransactions(Request $request, Organization $organization): JsonResponse
    {
        $page = $this->payments->walletHistory($this->profile($request, $organization), $this->cursor($request));

        return new JsonResponse(['data' => $page['data'], 'next_cursor' => $page['next_cursor']]);
    }

    /** What an hourly wallet charge paid for, and how much trial credit covered (CloudBill ADR-0062). */
    public function walletTransactionBreakdown(Request $request, Organization $organization, string $transaction): JsonResponse
    {
        return new JsonResponse(['data' => $this->payments->chargeBreakdown($this->profile($request, $organization), $transaction)]);
    }

    /** Trial (promotional) credits and where each was spent. */
    public function trialCredits(Request $request, Organization $organization): JsonResponse
    {
        return new JsonResponse(['data' => $this->payments->trialCredits($this->profile($request, $organization))]);
    }

    private function cursor(Request $request): ?string
    {
        $request->validate(['cursor' => ['nullable', 'string', 'max:512']]);

        return $request->string('cursor')->toString() ?: null;
    }

    private function profile(Request $request, Organization $organization): BillingProfile
    {
        if (! Membership::of($request, $organization)->can(Permission::ViewBilling)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
        $profile = BillingProfile::for($organization);

        return $profile->isSetUp() ? $profile : throw new ConflictHttpException('Set up billing details first.');
    }
}
