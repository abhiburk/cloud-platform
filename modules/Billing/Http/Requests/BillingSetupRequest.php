<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Site\Application\SignUpRules;

/**
 * Billing details, shaped like CloudBill's billing setup so its field errors map 1:1 (customer.legal_name,
 * address.subdivision_code, tax_id.value…). Only the basics are checked here; CloudBill checks countries, states and
 * tax ID formats. Our own rule: India needs a PIN code (it is printed on GST invoices).
 */
final class BillingSetupRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer' => ['required', 'array:type,legal_name,email,country_code'],
            'customer.type' => ['required', 'in:business,individual'],
            'customer.legal_name' => ['required', 'string', 'max:255'],
            'customer.email' => ['required', 'string', 'email:strict', 'max:320'],
            'customer.country_code' => ['required', 'string', 'size:2', app(SignUpRules::class)->countryRule()],
            'address' => ['required', 'array:line1,line2,city,region,subdivision_code,postal_code'],
            'address.line1' => ['required', 'string', 'max:255'],
            'address.line2' => ['nullable', 'string', 'max:255'],
            'address.city' => ['required', 'string', 'max:100'],
            'address.region' => ['nullable', 'string', 'max:100'],
            'address.subdivision_code' => ['nullable', 'string', 'max:10'],
            'address.postal_code' => ['nullable', 'required_if:customer.country_code,IN', 'string', 'max:20'],
            'tax_id' => ['nullable', 'array:type,value'],
            'tax_id.type' => ['required_with:tax_id', 'string', 'max:20'],
            'tax_id.value' => ['required_with:tax_id', 'string', 'max:64'],
            'billing_account' => ['required', 'array:currency,payment_model'],
            'billing_account.currency' => ['required', 'string', 'size:3'],
            'billing_account.payment_model' => ['required', 'in:prepaid,postpaid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['address.postal_code.required_if' => 'Enter the PIN code; it is printed on GST invoices.'];
    }

    protected function prepareForValidation(): void
    {
        // Country codes are compared exactly by the rules below (e.g. the PIN code rule for IN).
        $customer = $this->input('customer');
        if (is_array($customer) && is_string($customer['country_code'] ?? null)) {
            $this->merge(['customer' => [...$customer, 'country_code' => strtoupper($customer['country_code'])]]);
        }
    }

    /** @return array{customer: array<string, mixed>, address: array<string, mixed>, tax_id?: array<string, mixed>|null, billing_account: array<string, mixed>} */
    public function setup(): array
    {
        /** @var array{customer: array<string, mixed>, address: array<string, mixed>, tax_id?: array<string, mixed>|null, billing_account: array<string, mixed>} $data */
        $data = $this->validated();
        $data['customer']['email'] = mb_strtolower((string) $data['customer']['email']);
        $data['customer']['country_code'] = strtoupper((string) $data['customer']['country_code']);
        $data['billing_account']['billing_email'] = $data['customer']['email'];

        return $data;
    }
}
