<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * Service readiness as CloudBill decides it (contract §12.6). Webhooks bring changes; reading CloudBill is the
 * fallback. A readiness object only replaces what we have when its version is newer, so late or repeated
 * deliveries never roll it back.
 */
final readonly class Readiness
{
    public function __construct(private CloudBillClient $cloudBill) {}

    public function refresh(BillingProfile $profile): BillingProfile
    {
        if (! $profile->isSetUp()) {
            return $profile;
        }
        $body = $this->cloudBill->get("billing-accounts/{$profile->cloudbill_billing_account_id}/readiness");
        $this->apply(is_array($body['data'] ?? null) ? $body['data'] : []);

        return $profile->refresh();
    }

    /** @param  array<string, mixed>  $readiness  CloudBill's billing_account_readiness object */
    public function apply(array $readiness): void
    {
        $account = $readiness['billing_account_id'] ?? null;
        $version = $readiness['version'] ?? null;
        if (! is_string($account) || ! is_int($version)) {
            return;
        }
        BillingProfile::query()->where('cloudbill_billing_account_id', $account)->where('readiness_version', '<', $version)->update([
            'ready_for_service' => ($readiness['ready_for_service'] ?? false) === true,
            'readiness_reason' => is_string($readiness['reason'] ?? null) ? $readiness['reason'] : null,
            'readiness_version' => $version,
            'readiness_changed_at' => is_string($readiness['changed_at'] ?? null) ? $readiness['changed_at'] : now(),
            'updated_at' => now(),
        ]);
    }
}
