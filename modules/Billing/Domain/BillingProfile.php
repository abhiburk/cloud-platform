<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Organizations\Domain\Organization;

/**
 * An organization's billing in CloudBill: its customer and default billing account, the choices made at setup, and
 * the last service readiness CloudBill reported (CloudBill decides; we only follow).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $setup_idempotency_key
 * @property string|null $customer_type
 * @property string|null $payment_model
 * @property string|null $currency
 * @property string|null $country_code
 * @property string|null $cloudbill_customer_id
 * @property string|null $cloudbill_billing_account_id
 * @property string|null $cloudbill_subscription_id
 * @property bool $ready_for_service
 * @property string|null $readiness_reason
 * @property CarbonImmutable|null $onboarded_at set once, when setup was first finished
 * @property int $readiness_version
 * @property CarbonImmutable|null $readiness_changed_at
 * @property CarbonImmutable|null $restricted_at CloudBill restricted the account: nothing new is created or started
 * @property CarbonImmutable|null $suspended_at CloudBill suspended the account: machines stopped, nothing created or started
 * @property CarbonImmutable|null $terminate_requested_at CloudBill asked to terminate; staff delete, never the portal on its own
 * @property string|null $trial_credit_status granted, refused (used before or not offered) or pending (CloudBill to be asked again)
 * @property CarbonImmutable|null $trial_credit_expires_at
 * @property CarbonImmutable|null $trial_reminded_at
 * @property string|null $enforcement_reason CloudBill's trigger (invoice_overdue, wallet_negative_balance, …)
 */
class BillingProfile extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ready_for_service' => 'boolean', 'readiness_version' => 'integer', 'readiness_changed_at' => 'immutable_datetime', 'onboarded_at' => 'immutable_datetime', 'restricted_at' => 'immutable_datetime', 'suspended_at' => 'immutable_datetime', 'terminate_requested_at' => 'immutable_datetime', 'trial_credit_expires_at' => 'immutable_datetime', 'trial_reminded_at' => 'immutable_datetime'];
    }

    public static function for(Organization $organization): self
    {
        return self::query()->firstOrCreate(['organization_id' => $organization->id], ['setup_idempotency_key' => (string) Str::uuid()]);
    }

    /** Setup was finished once; an empty wallet later is "add funds", never setup again. */
    public function hasOnboarded(): bool
    {
        return $this->onboarded_at !== null;
    }

    public function isSetUp(): bool
    {
        return $this->cloudbill_billing_account_id !== null;
    }
}
