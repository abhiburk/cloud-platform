<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\Notification;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Events\BillingReady;
use Modules\Billing\Notifications\BillingStatusChanged;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;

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
        $ready = ($readiness['ready_for_service'] ?? false) === true;
        $reason = is_string($readiness['reason'] ?? null) ? $readiness['reason'] : null;
        $profiles = BillingProfile::query()->where('cloudbill_billing_account_id', $account)->where('readiness_version', '<', $version)->get();
        foreach ($profiles as $profile) {
            // Conditional on the version, so a webhook and a poll racing each other change (and email) only once.
            $changed = BillingProfile::query()->whereKey($profile->id)->where('readiness_version', '<', $version)->update([
                'ready_for_service' => $ready,
                'readiness_reason' => $reason,
                'readiness_version' => $version,
                'readiness_changed_at' => is_string($readiness['changed_at'] ?? null) ? $readiness['changed_at'] : now(),
                'updated_at' => now(),
            ]);
            if ($changed === 1) {
                if ($ready) {
                    BillingProfile::query()->whereKey($profile->id)->whereNull('onboarded_at')->update(['onboarded_at' => now()]);
                }
                $this->announce($profile, $ready, $reason);
                if ($ready) {
                    BillingReady::dispatch($profile->organization_id);
                }
            }
        }
    }

    /** Emails the moments the customer was told to wait for. */
    private function announce(BillingProfile $before, bool $ready, ?string $reason): void
    {
        $status = match (true) {
            $ready && ! $before->ready_for_service && ! $before->hasOnboarded() => 'ready',
            $reason === 'postpaid_rejected' && $before->readiness_reason !== 'postpaid_rejected' => 'postpaid_rejected',
            default => null,
        };
        $organization = Organization::query()->find($before->organization_id);
        if ($status === null || $organization === null) {
            return;
        }
        Notification::send(BillingContacts::of($organization->id, Permission::ViewBilling), new BillingStatusChanged($status, $organization->name));
    }
}
