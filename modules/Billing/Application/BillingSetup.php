<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Sets an organization's billing up in CloudBill with one idempotent call (contract §12.2): customer, address, tax ID
 * and the default billing account. The organization id is the customer's `external_id`. CloudBill checks everything
 * (states, tax ID formats, GSTIN state against the address); its field errors come back under the same names.
 */
final readonly class BillingSetup
{
    public function __construct(private CloudBillClient $cloudBill, private Readiness $readiness, private BillingRequirements $requirements) {}

    /** @param  array{customer: array<string, mixed>, address: array<string, mixed>, tax_id?: array<string, mixed>|null, billing_account: array<string, mixed>}  $input */
    public function setUp(Organization $organization, array $input): BillingProfile
    {
        $profile = BillingProfile::for($organization);
        if ($profile->isSetUp()) {
            throw new ConflictHttpException('Billing is already set up for this organization.');
        }
        if (! in_array($input['billing_account']['payment_model'] ?? null, $this->requirements->get()['payment_models'], true)) {
            throw ValidationException::withMessages(['billing_account.payment_model' => 'Choose one of the offered ways to pay.']);
        }

        // Organizations are created automatically, named after the person who signed up; the legal name is the better
        // name (for the billing account too). One the customer named themselves is kept.
        $creator = $organization->created_by === null ? null : User::query()->find($organization->created_by);
        $legalName = is_string($input['customer']['legal_name'] ?? null) ? $input['customer']['legal_name'] : null;
        $name = $creator !== null && $legalName !== null && $organization->name === $creator->name ? mb_substr($legalName, 0, 120) : $organization->name;

        $body = [
            'customer' => [...$input['customer'], 'external_id' => $organization->id],
            'address' => [...$input['address'], 'country_code' => $input['customer']['country_code'] ?? null],
            'tax_id' => $input['tax_id'] ?? null,
            'billing_account' => [...$input['billing_account'], 'name' => $name],
        ];
        $body = array_filter($body, static fn (mixed $v): bool => $v !== null);
        try {
            $result = $this->cloudBill->post('billing-setups', $body, self::idempotencyKey($profile, $body));
        } catch (CloudBillException $exception) {
            if ($exception->isValidation()) {
                throw ValidationException::withMessages($exception->fieldErrors !== [] ? $exception->fieldErrors : ['customer' => [$exception->getMessage()]]);
            }
            throw $exception;
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        if ($name !== $organization->name) {
            $organization->forceFill(['name' => $name])->save();
        }
        $profile->forceFill([
            'customer_type' => $input['customer']['type'] ?? null,
            'payment_model' => $input['billing_account']['payment_model'],
            'currency' => $input['billing_account']['currency'] ?? null,
            'country_code' => $input['customer']['country_code'] ?? null,
            'cloudbill_customer_id' => $data['customer']['id'] ?? null,
            'cloudbill_billing_account_id' => $data['billing_account']['id'] ?? null,
        ])->save();
        $this->recordAccountNumber($profile, $organization);

        return $this->readiness->refresh($profile);
    }

    /**
     * Puts the organization's account number on its CloudBill customer (metadata), so staff find it there and
     * documents can show it. Best effort: billing works without it, and setUp must not fail over it.
     */
    public function recordAccountNumber(BillingProfile $profile, Organization $organization): void
    {
        if ($profile->cloudbill_customer_id === null || $organization->account_number === null) {
            return;
        }
        try {
            $this->cloudBill->patch("customers/{$profile->cloudbill_customer_id}", ['metadata' => ['account_number' => $organization->account_number]]);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The same details always send the same key, so a repeated submit or a network retry can never create a second
     * customer; corrected details (after a field error) get a new key, because CloudBill refuses a key reused with a
     * different body. Once a setup succeeds, setUp() refuses any further attempt.
     *
     * @param  array<string, mixed>  $body
     */
    private static function idempotencyKey(BillingProfile $profile, array $body): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            ksort($value);

            return array_map($canonical, $value);
        };

        return 'setup-'.substr(hash('sha256', $profile->setup_idempotency_key.'|'.json_encode($canonical($body), JSON_THROW_ON_ERROR)), 0, 48);
    }

    /** Switches prepaid ↔ postpaid (e.g. "start now with a prepaid wallet" after a postpaid review or rejection). */
    public function switchPaymentModel(BillingProfile $profile, string $model): BillingProfile
    {
        $this->cloudBill->patch("billing-accounts/{$profile->cloudbill_billing_account_id}", ['payment_model' => $model]);
        $profile->forceFill(['payment_model' => $model])->save();

        return $this->readiness->refresh($profile);
    }
}
