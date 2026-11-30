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
 * @property int $readiness_version
 * @property CarbonImmutable|null $readiness_changed_at
 */
class BillingProfile extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ready_for_service' => 'boolean', 'readiness_version' => 'integer', 'readiness_changed_at' => 'immutable_datetime'];
    }

    public static function for(Organization $organization): self
    {
        return self::query()->firstOrCreate(['organization_id' => $organization->id], ['setup_idempotency_key' => (string) Str::uuid()]);
    }

    public function isSetUp(): bool
    {
        return $this->cloudbill_billing_account_id !== null;
    }
}
