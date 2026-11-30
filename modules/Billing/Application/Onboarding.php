<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;

/**
 * Where an organization is between billing details and ready for service (docs/ONBOARDING_JOURNEY.md §2). The
 * next step follows CloudBill's readiness reason, never our own guess; we read CloudBill again while not ready.
 */
final readonly class Onboarding
{
    public function __construct(private Readiness $readiness, private Verification $verification, private Funding $funding, private BillingRequirements $requirements) {}

    /** @return array<string, mixed> */
    public function state(Organization $organization, bool $refresh = true): array
    {
        $profile = BillingProfile::for($organization);
        if ($refresh && $profile->isSetUp() && ! $profile->ready_for_service) {
            $profile = $this->readiness->refresh($profile);
        }
        $kyc = $profile->isSetUp() ? $this->verification->latest($profile) : null;
        $currency = $profile->currency;

        return [
            'object' => 'billing_onboarding',
            'set_up' => $profile->isSetUp(),
            'next' => $this->next($profile, $kyc?->status),
            'ready_for_service' => $profile->ready_for_service,
            'readiness_reason' => $profile->readiness_reason,
            'customer_type' => $profile->customer_type,
            'payment_model' => $profile->payment_model,
            'currency' => $currency,
            'verification_applies' => $this->requirements->verificationApplies($profile->customer_type, $profile->payment_model),
            'verification' => $kyc === null ? null : ['status' => $kyc->status, 'method' => $kyc->method, 'note' => $kyc->note, 'checked_at' => $kyc->created_at->toIso8601ZuluString()],
            'minimum_top_up' => $currency === null ? null : $this->funding->minimumTopUp($currency),
            'starting_credit_limit' => $currency === null ? null : $this->funding->startingCreditLimit($currency),
            'payment_method_required' => $this->requirements->setting('billing_accounts.postpaid_requires_payment_method') === true,
            'postpaid_requires_approval' => $this->requirements->setting('billing_accounts.postpaid_requires_approval') === true,
            // Local development only: the hosted payment pages cannot confirm to a laptop, so the screens offer a simulation.
            'simulation_available' => app()->isLocal(),
        ];
    }

    private function next(BillingProfile $profile, ?string $kycStatus): string
    {
        if (! $profile->isSetUp()) {
            return 'billing_details';
        }
        if ($profile->ready_for_service) {
            return 'ready';
        }

        return match ($profile->readiness_reason) {
            'awaiting_verification' => $kycStatus === 'pending' ? 'verification_pending' : 'verification',
            'verification_rejected' => 'verification',
            'awaiting_top_up' => 'add_funds',
            'awaiting_payment_method' => 'payment_method',
            'awaiting_postpaid_approval' => 'approval',
            'postpaid_rejected' => 'postpaid_rejected',
            'account_suspended', 'account_closed' => 'blocked',
            default => 'checking',
        };
    }
}
