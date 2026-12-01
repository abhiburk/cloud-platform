<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Funding;
use Modules\Billing\Application\PaymentMethods;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Saved cards and UPI AutoPay: seeing needs `billing.view`; adding, choosing the default and removing need `billing.manage`. */
final readonly class PaymentMethodController
{
    public function __construct(private PaymentMethods $methods, private Funding $funding) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        return new JsonResponse(['data' => $this->methods->list($this->profile($request, $organization, Permission::ViewBilling))]);
    }

    /** Starts adding one: CloudBill's hosted page saves it at the gateway, then returns to the payment methods page. */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $profile = $this->profile($request, $organization, Permission::ManageBilling);
        $request->validate(['type' => ['required', 'in:card,upi_autopay']]);
        /** @var 'card'|'upi_autopay' $type */
        $type = $request->string('type')->toString();

        return new JsonResponse(['data' => ['object' => 'payment_method_link', ...$this->funding->paymentMethodLink($profile, $type, '/billing/payment-methods')]], 201);
    }

    public function makeDefault(Request $request, Organization $organization, string $paymentMethod): JsonResponse
    {
        return new JsonResponse(['data' => $this->methods->makeDefault($this->profile($request, $organization, Permission::ManageBilling), $paymentMethod)]);
    }

    public function destroy(Request $request, Organization $organization, string $paymentMethod): JsonResponse
    {
        $this->methods->remove($this->profile($request, $organization, Permission::ManageBilling), $paymentMethod);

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
