<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\KycCheck;
use Modules\Billing\Kyc\KycProvider;
use Modules\Billing\Notifications\IdentityCheckReviewed;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;

/**
 * Identity check (onboarding step 4): the provider checks the details; we keep and send CloudBill only the result,
 * the method and the provider's reference (contract §12.8), never the PAN or Aadhaar number.
 */
final readonly class Verification
{
    public function __construct(private KycProvider $provider, private CloudBillClient $cloudBill, private Readiness $readiness, private TrialCredits $trials) {}

    /** @param  array<string, string>  $details */
    public function verify(BillingProfile $profile, User $user, string $method, array $details, string $legalName): KycCheck
    {
        if (! in_array($method, ['pan', 'aadhaar_otp'], true)) {
            throw new \InvalidArgumentException("Unknown verification method {$method}.");
        }
        $result = $this->provider->verify($method, $details, $legalName);
        $check = KycCheck::query()->create([
            'organization_id' => $profile->organization_id, 'requested_by' => $user->id, 'provider' => $this->provider->name(),
            'method' => $method, 'status' => $result->status, 'provider_reference' => $result->reference, 'note' => $result->note,
            'identity_hash' => $result->subject === null ? null : TrialCredits::identity($method, $result->subject),
        ]);
        $this->cloudBill->post("customers/{$profile->cloudbill_customer_id}/verification", array_filter([
            'status' => $result->status, 'method' => $method, 'reference' => $result->reference, 'note' => $result->note,
        ], static fn (?string $v): bool => $v !== null));
        if ($check->status === 'verified') {
            $this->trials->ask($profile, $check);   // before readiness: the credit can make a prepaid account ready
        }
        $this->readiness->refresh($profile);

        return $check;
    }

    /**
     * Staff decide a check that went to manual review. CloudBill gets the result and the customer an email (the
     * "We're checking your details" screen promised one).
     *
     * @param  'verified'|'rejected'  $status
     */
    public function review(KycCheck $check, string $status, ?string $note, Staff $staff): KycCheck
    {
        if ($check->status !== 'pending') {
            throw new \DomainException('Only a check waiting for review can be decided.');
        }
        $profile = BillingProfile::query()->where('organization_id', $check->organization_id)->firstOrFail();
        $this->cloudBill->post("customers/{$profile->cloudbill_customer_id}/verification", array_filter([
            'status' => $status, 'method' => $check->method, 'reference' => $check->provider_reference, 'note' => $note,
        ], static fn (?string $v): bool => $v !== null));
        $check->forceFill(['status' => $status, 'note' => $note, 'reviewed_by' => $staff->id, 'reviewed_at' => now()])->save();
        if ($status === 'verified') {
            $this->trials->ask($profile, $check);
        }
        $this->readiness->refresh($profile);

        $organization = Organization::query()->findOrFail($check->organization_id);
        Notification::send(BillingContacts::of($organization->id, Permission::ManageBillingDetails), new IdentityCheckReviewed($check, $organization->name));

        return $check;
    }

    public function latest(BillingProfile $profile): ?KycCheck
    {
        return KycCheck::query()->where('organization_id', $profile->organization_id)->latest()->first();
    }
}
