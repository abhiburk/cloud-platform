<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Catalog\Domain\BillingCycle;

/** A new VPC (docs/NETWORKING.md, VPCs). */
final class VpcRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'region_id' => ['required', 'uuid'],
            /** A VPC type (a network type of kind vpc). */
            'type_id' => ['required', 'uuid'],
            /** /16 to /24; the next free 10.N.0.0/16 when left out. */
            'cidr' => ['nullable', 'string', 'max:18'],
            'billing_cycle' => ['sometimes', BillingCycle::rule()],
            'paid_monthly' => ['sometimes', 'boolean'],
            'project_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like prod-vpc.'];
    }

    /** @return array{name: string, region_id: string, type_id: string, cidr: string|null, billing_cycle: string, paid_monthly: bool} */
    public function vpc(): array
    {
        return ['name' => $this->string('name')->toString(), 'region_id' => $this->string('region_id')->toString(), 'type_id' => $this->string('type_id')->toString(),
            'cidr' => $this->filled('cidr') ? $this->string('cidr')->trim()->toString() : null, 'billing_cycle' => $this->string('billing_cycle', 'hourly')->toString(), 'paid_monthly' => $this->boolean('paid_monthly')];
    }
}
