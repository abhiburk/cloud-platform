<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\InvoiceContacts;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Http\Requests\BillingContactRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Who gets invoices, receipts and payment notices: seeing needs `billing.view`; adding, changing and removing need
 * `billing.details` (owner and billing role).
 */
final readonly class BillingContactController
{
    public function __construct(private InvoiceContacts $contacts) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        return new JsonResponse(['data' => $this->contacts->list($this->profile($request, $organization, Permission::ViewBilling))]);
    }

    public function store(BillingContactRequest $request, Organization $organization): JsonResponse
    {
        $profile = $this->profile($request, $organization, Permission::ManageBillingDetails);
        $phone = $request->validated('phone');

        return new JsonResponse(['data' => $this->contacts->create($profile, $request->string('name')->trim()->toString(), mb_strtolower($request->string('email')->trim()->toString()),
            is_string($phone) ? $phone : null, $request->boolean('billing_emails', true))], 201);
    }

    public function update(BillingContactRequest $request, Organization $organization, string $billingContact): JsonResponse
    {
        /** @var array{name?: string, email?: string, phone?: string|null, billing_emails?: bool, is_primary?: bool} $changes */
        $changes = $request->validated();
        if (isset($changes['is_primary'])) {
            $changes['is_primary'] = true;
        }

        return new JsonResponse(['data' => $this->contacts->update($this->profile($request, $organization, Permission::ManageBillingDetails), $billingContact, $changes)]);
    }

    public function destroy(Request $request, Organization $organization, string $billingContact): JsonResponse
    {
        $this->contacts->remove($this->profile($request, $organization, Permission::ManageBillingDetails), $billingContact);

        return new JsonResponse(null, 204);
    }

    private function profile(Request $request, Organization $organization, Permission $permission): BillingProfile
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
        $profile = BillingProfile::for($organization);

        return $profile->isSetUp() ? $profile : throw new ConflictHttpException('Set up billing details first.');
    }
}
