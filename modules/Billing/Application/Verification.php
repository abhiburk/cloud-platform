<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Models\User;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\KycCheck;
use Modules\Billing\Kyc\KycProvider;

/**
 * Identity check (onboarding step 4): the provider checks the details; we keep and send CloudBill only the result,
 * the method and the provider's reference (contract §12.8), never the PAN or Aadhaar number.
 */
final readonly class Verification
{
    public function __construct(private KycProvider $provider, private CloudBillClient $cloudBill, private Readiness $readiness) {}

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
        ]);
        $this->cloudBill->post("customers/{$profile->cloudbill_customer_id}/verification", array_filter([
            'status' => $result->status, 'method' => $method, 'reference' => $result->reference, 'note' => $result->note,
        ], static fn (?string $v): bool => $v !== null));
        $this->readiness->refresh($profile);

        return $check;
    }

    public function latest(BillingProfile $profile): ?KycCheck
    {
        return KycCheck::query()->where('organization_id', $profile->organization_id)->latest()->first();
    }
}
