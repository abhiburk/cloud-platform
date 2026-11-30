<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;

/**
 * Billing details after setup: legal name, billing email, the invoice address and the tax ID, read from and written to
 * CloudBill (the platform keeps no copy). Customer type, country, currency and payment model stay as set up.
 *
 * A tax registration number never changes in CloudBill: a new one is added, the billing account switched to it, then
 * the old one archived (kept for past invoices). Each call is safe to repeat; a later failure leaves earlier changes
 * saved and the form shows what still needs fixing.
 */
final readonly class BillingDetails
{
    public function __construct(private CloudBillClient $cloudBill, private BillingRequirements $requirements) {}

    /** @return array<string, mixed> */
    public function get(BillingProfile $profile): array
    {
        [$customer, $account, $address, $taxId] = $this->current($profile);

        return [
            'object' => 'billing_details',
            'customer_type' => $customer['type'] ?? null, 'country_code' => $customer['country_code'] ?? null,
            'currency' => $profile->currency, 'payment_model' => $profile->payment_model,
            'customer' => ['legal_name' => $customer['legal_name'] ?? null, 'email' => $customer['email'] ?? null],
            'address' => $address === null ? null : array_intersect_key($address, array_flip(['line1', 'line2', 'city', 'region', 'subdivision_code', 'postal_code'])),
            'tax_id' => $taxId === null ? null : ['type' => $taxId['type'], 'value' => $taxId['value']],
        ];
    }

    /**
     * @param  array{customer: array{legal_name: string, email: string}, address: array<string, string|null>, tax_id: array{type: string, value: string}|null}  $input
     * @return array<string, mixed>
     */
    public function update(BillingProfile $profile, array $input): array
    {
        [$customer, $account, $address, $taxId] = $this->current($profile);
        $customerId = (string) $profile->cloudbill_customer_id;
        $country = (string) ($customer['country_code'] ?? '');

        $requiresTaxId = ($customer['type'] ?? null) === 'business' && (bool) ($this->country($country)['tax_id_required_for_business'] ?? false);
        if ($requiresTaxId && $input['tax_id'] === null) {
            throw ValidationException::withMessages(['tax_id.value' => 'A business in this country needs a tax ID on its invoices.']);
        }

        $changes = array_diff_assoc($input['customer'], ['legal_name' => $customer['legal_name'] ?? null, 'email' => $customer['email'] ?? null]);
        if ($changes !== []) {
            $this->call('customer.', fn () => $this->cloudBill->patch("customers/{$customerId}", $changes));
        }

        $addressChanges = $address === null ? $input['address'] : array_diff_assoc($input['address'], array_intersect_key($address, $input['address']));
        if ($addressChanges !== []) {
            $this->call('address.', fn () => $address === null
                ? $this->cloudBill->patch("billing-accounts/{$profile->cloudbill_billing_account_id}", ['billing_address_id' => $this->cloudBill->post("customers/{$customerId}/addresses", [...$input['address'], 'country_code' => $country])['data']['id']])
                : $this->cloudBill->patch("customers/{$customerId}/addresses/{$address['id']}", $addressChanges));
        }

        $wanted = $input['tax_id'];
        if ($wanted !== null && ($taxId === null || $taxId['type'] !== $wanted['type'] || strtoupper((string) $taxId['value']) !== strtoupper($wanted['value']))) {
            $created = $this->call('tax_id.', fn () => $this->cloudBill->post("customers/{$customerId}/tax-ids", array_filter([
                'type' => $wanted['type'], 'value' => $wanted['value'], 'country_code' => $country,
                'subdivision_code' => $input['address']['subdivision_code'] ?? null, 'registered_name' => $input['customer']['legal_name'],
            ], static fn (?string $v): bool => $v !== null), 'tax-id-'.hash('sha256', $customerId.'|'.$wanted['type'].'|'.strtoupper($wanted['value']))));
            $this->call('tax_id.', fn () => $this->cloudBill->patch("billing-accounts/{$profile->cloudbill_billing_account_id}", ['tax' => ['tax_id_id' => $created['data']['id']]]));
            if ($taxId !== null) {
                $this->cloudBill->delete("customers/{$customerId}/tax-ids/{$taxId['id']}");
            }
        } elseif ($wanted === null && $taxId !== null) {
            $this->call('tax_id.', fn () => $this->cloudBill->patch("billing-accounts/{$profile->cloudbill_billing_account_id}", ['tax' => ['tax_id_id' => null]]));
            $this->cloudBill->delete("customers/{$customerId}/tax-ids/{$taxId['id']}");
        }

        return $this->get($profile);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>|null, 3: array<string, mixed>|null} */
    private function current(BillingProfile $profile): array
    {
        $customerId = (string) $profile->cloudbill_customer_id;
        $customer = $this->cloudBill->get("customers/{$customerId}")['data'] ?? [];
        $account = $this->cloudBill->get("billing-accounts/{$profile->cloudbill_billing_account_id}")['data'] ?? [];
        $find = function (string $list, mixed $id) use ($customerId): ?array {
            if (! is_string($id)) {
                return null;
            }
            foreach ($this->cloudBill->get("customers/{$customerId}/{$list}", ['per_page' => 100])['data'] ?? [] as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    return $item;
                }
            }

            return null;
        };

        return [$customer, $account, $find('addresses', $account['billing_address_id'] ?? null), $find('tax-ids', $account['tax']['tax_id_id'] ?? null)];
    }

    /** @return array<string, mixed> */
    private function country(string $code): array
    {
        foreach ($this->requirements->get()['countries'] as $country) {
            if (($country['code'] ?? null) === $code) {
                return $country;
            }
        }

        return [];
    }

    /**
     * CloudBill's field errors come back on the form's own fields (`legal_name` → `customer.legal_name`).
     *
     * @param  callable(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function call(string $prefix, callable $call): array
    {
        try {
            return $call();
        } catch (CloudBillException $exception) {
            if (! $exception->isValidation()) {
                throw $exception;
            }
            $errors = [];
            foreach ($exception->fieldErrors as $field => $messages) {
                $errors[str_starts_with($field, $prefix) ? $field : $prefix.$field] = $messages;
            }
            throw ValidationException::withMessages($errors !== [] ? $errors : [rtrim($prefix, '.') => [$exception->getMessage()]]);
        }
    }
}
