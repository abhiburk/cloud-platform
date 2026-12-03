<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Catalog\Domain\BillingCycle;

/** A new network: a name, a region, a network offering, optionally its private range, and how it is billed. */
final class NetworkRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'region_id' => ['required', 'uuid'],
            'offering_id' => ['required', 'uuid'],
            'cidr' => ['nullable', 'string', 'max:18'],
            'billing_cycle' => ['sometimes', BillingCycle::rule()],
            'coupon' => ['nullable', 'string', 'max:50'],
            /** Yearly billing collected in 12 monthly instalments (a one-year commitment). */
            'paid_monthly' => ['sometimes', 'boolean'],
            'project_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like backend-prod.'];
    }

    /** @return array{name: string, region_id: string, offering_id: string, cidr: string|null, billing_cycle: string, paid_monthly: bool} */
    public function network(): array
    {
        return ['name' => $this->string('name')->toString(), 'region_id' => $this->string('region_id')->toString(), 'offering_id' => $this->string('offering_id')->toString(),
            'cidr' => $this->filled('cidr') ? $this->string('cidr')->trim()->toString() : null, 'billing_cycle' => $this->string('billing_cycle', 'hourly')->toString(), 'paid_monthly' => $this->boolean('paid_monthly')];
    }
}
