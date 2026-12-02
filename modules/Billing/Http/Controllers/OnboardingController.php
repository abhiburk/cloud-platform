<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\AccountStatus;
use Modules\Billing\Application\Balance;
use Modules\Billing\Application\BillingDetails;
use Modules\Billing\Application\BillingRequirements;
use Modules\Billing\Application\BillingSetup;
use Modules\Billing\Application\Funding;
use Modules\Billing\Application\Onboarding;
use Modules\Billing\Application\Verification;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Http\Requests\BillingDetailsRequest;
use Modules\Billing\Http\Requests\BillingSetupRequest;
use Modules\Billing\Http\Requests\FundingRequest;
use Modules\Billing\Http\Requests\LowBalanceAlertRequest;
use Modules\Billing\Http\Requests\VerificationRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The billing part of onboarding: what to ask, billing details, identity check, and paying in.
 * Any member sees the state; billing details and identity checks need `billing.details` (owner, billing); paying in
 * needs `billing.manage` (owner, admin, billing).
 */
final readonly class OnboardingController
{
    public function __construct(private AccountStatus $status, private BillingRequirements $requirements, private BillingSetup $setup, private Onboarding $onboarding,
        private Verification $verification, private Funding $funding, private BillingDetails $details, private Balance $balance, private CloudBillClient $cloudBill) {}

    /** Countries, states, tax ID types, payment models, currencies and the relevant CloudBill settings. */
    public function requirements(Request $request, Organization $organization): JsonResponse
    {
        Membership::of($request, $organization);

        return new JsonResponse(['data' => ['object' => 'billing_requirements', ...$this->requirements->get()]]);
    }

    /** Where onboarding stands and what comes next (re-read from CloudBill while not ready). */
    public function show(Request $request, Organization $organization): JsonResponse
    {
        Membership::of($request, $organization);

        return new JsonResponse(['data' => $this->onboarding->state($organization)]);
    }

    /**
     * Whether the account is restricted, suspended or being closed by CloudBill's enforcement, or has a restriction
     * ahead, and why. Every member sees it: it decides what they can create.
     *
     * @response array{data: array{state: 'active'|'at_risk'|'restricted'|'suspended'|'closing', reason: string|null, since: string|null, next: array{action: string, at: string}|null}}
     */
    public function accountStatus(Request $request, Organization $organization): JsonResponse
    {
        Membership::of($request, $organization);

        return new JsonResponse(['data' => $this->status->of(BillingProfile::for($organization))]);
    }

    /** Creates the CloudBill customer and billing account in one step. */
    public function setUp(BillingSetupRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBillingDetails);
        $this->setup->setUp($organization, $request->setup());

        return new JsonResponse(['data' => $this->onboarding->state($organization, refresh: false)], 201);
    }

    /** The billing details on record in CloudBill (legal name, email, invoice address, tax ID). */
    public function details(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => $this->details->get($this->profile($organization))]);
    }

    /** Corrects billing details after setup; customer type, country, currency and payment model stay. */
    public function updateDetails(BillingDetailsRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBillingDetails);

        return new JsonResponse(['data' => $this->details->update($this->profile($organization), $request->details())]);
    }

    /** What the organization can spend, from CloudBill: wallet balance (prepaid) or credit used and left (pay later). */
    public function balance(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewBilling);

        return new JsonResponse(['data' => $this->balance->of($this->profile($organization))]);
    }

    /**
     * The prepaid wallet's low-balance alert: CloudBill tells billing members (inbox and email) when the wallet drops
     * below it, and the top bar turns amber. Null puts it back to the default (twice the minimum balance). Never below
     * the minimum balance, where service would already stop.
     */
    public function lowBalanceAlert(LowBalanceAlertRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        $profile = $this->profile($organization);
        if ($profile->payment_model !== 'prepaid') {
            throw ValidationException::withMessages(['amount' => 'Only prepaid wallets have a low-balance alert.']);
        }
        $amount = $request->validated('amount');
        $minimum = $this->balance->of($profile)['wallet']['minimum_balance']['amount'] ?? null;
        if (is_string($amount) && is_numeric($amount) && is_string($minimum) && is_numeric($minimum) && bccomp($amount, $minimum, 2) <= 0) {
            throw ValidationException::withMessages(['amount' => "Choose more than the minimum balance ({$minimum}): below that, service already stops."]);
        }
        $this->cloudBill->patch("billing-accounts/{$profile->cloudbill_billing_account_id}/wallet", ['low_balance_threshold' => is_string($amount) ? $amount : null]);

        return new JsonResponse(['data' => $this->balance->of($profile)]);
    }

    /** Runs an identity check and records only its result with CloudBill. */
    public function verify(VerificationRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBillingDetails);
        $profile = $this->profile($organization);
        $user = $request->user();
        $details = array_filter(['pan' => $request->input('pan'), 'otp' => $request->input('otp')], 'is_string');
        $this->verification->verify($profile, $user instanceof User ? $user : throw new \LogicException, $request->string('method')->toString(), $details, $organization->name);

        return new JsonResponse(['data' => $this->onboarding->state($organization, refresh: false)]);
    }

    /** A hosted page to add funds; shows amount, GST and total from CloudBill before the customer goes there. */
    public function topUpLink(FundingRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);

        return new JsonResponse(['data' => ['object' => 'top_up_link', ...$this->funding->topUpLink($this->profile($organization), $request->string('amount')->toString())]], 201);
    }

    /** A hosted page to save a card or UPI AutoPay for paying later. */
    public function paymentMethodLink(FundingRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBilling);
        /** @var 'card'|'upi_autopay' $type */
        $type = $request->string('type')->toString();

        return new JsonResponse(['data' => ['object' => 'payment_method_link', ...$this->funding->paymentMethodLink($this->profile($organization), $type)]], 201);
    }

    /** Switches between prepaid and pay later. */
    public function paymentModel(FundingRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageBillingDetails);
        $this->setup->switchPaymentModel($this->profile($organization), $request->string('payment_model')->toString());

        return new JsonResponse(['data' => $this->onboarding->state($organization, refresh: false)]);
    }

    /** LOCAL DEVELOPMENT ONLY: pretend the hosted card-setup page was completed (404 everywhere else). */
    public function simulate(Request $request, Organization $organization): JsonResponse
    {
        abort_unless(app()->isLocal(), 404);
        $this->authorize($request, $organization, Permission::ManageBilling);
        $this->funding->simulateSavedCard($this->profile($organization));

        return new JsonResponse(['data' => $this->onboarding->state($organization)]);
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }

    private function profile(Organization $organization): BillingProfile
    {
        $profile = BillingProfile::for($organization);

        return $profile->isSetUp() ? $profile : throw new ConflictHttpException('Set up billing details first.');
    }
}
