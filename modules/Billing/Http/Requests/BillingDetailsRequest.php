<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Changes to billing details after setup. CloudBill checks states, PIN codes and tax ID formats and has the final word. */
final class BillingDetailsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer' => ['required', 'array:legal_name,email'],
            'customer.legal_name' => ['required', 'string', 'max:255'],
            'customer.email' => ['required', 'string', 'email:strict', 'max:320'],
            'address' => ['required', 'array:line1,line2,city,region,subdivision_code,postal_code'],
            'address.line1' => ['required', 'string', 'max:255'],
            'address.line2' => ['nullable', 'string', 'max:255'],
            'address.city' => ['required', 'string', 'max:100'],
            'address.region' => ['nullable', 'string', 'max:100'],
            'address.subdivision_code' => ['nullable', 'string', 'max:10'],
            'address.postal_code' => ['nullable', 'string', 'max:20'],
            'tax_id' => ['nullable', 'array:type,value'],
            'tax_id.type' => ['required_with:tax_id', 'string', 'max:20'],
            'tax_id.value' => ['required_with:tax_id', 'string', 'max:64'],
        ];
    }

    /** @return array{customer: array{legal_name: string, email: string}, address: array<string, string|null>, tax_id: array{type: string, value: string}|null} */
    public function details(): array
    {
        /** @var array{legal_name: string, email: string} $customer */
        $customer = $this->validated('customer');
        /** @var array<string, string|null> $address */
        $address = $this->validated('address');
        /** @var array{type: string, value: string}|null $taxId */
        $taxId = $this->validated('tax_id');

        return [
            'customer' => ['legal_name' => trim($customer['legal_name']), 'email' => trim($customer['email'])],
            'address' => array_map(static fn (?string $v): ?string => $v === null || trim($v) === '' ? null : trim($v), $address + ['line2' => null, 'region' => null, 'subdivision_code' => null, 'postal_code' => null]),
            'tax_id' => $taxId === null || trim($taxId['value']) === '' ? null : ['type' => $taxId['type'], 'value' => strtoupper(str_replace(' ', '', $taxId['value']))],
        ];
    }
}
