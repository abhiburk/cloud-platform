<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A new machine: a hostname-style name, the catalog choices, an SSH key and whether it gets a public IPv4 address. */
final class MachineRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'region_id' => ['required', 'uuid'],
            'image_id' => ['required', 'uuid'],
            'size_id' => ['required', 'uuid'],
            'ssh_key_id' => ['nullable', 'uuid'],
            'public_ipv4' => ['boolean'],
            'billing_cycle' => ['sometimes', 'in:hourly,monthly,annual'],
            'network_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web-prod-01.'];
    }

    /** @return array{name: string, region_id: string, image_id: string, size_id: string, ssh_key_id: string|null, public_ipv4: bool, billing_cycle: string, network_id: string|null} */
    public function machine(): array
    {
        return ['name' => $this->string('name')->toString(), 'region_id' => $this->string('region_id')->toString(), 'image_id' => $this->string('image_id')->toString(),
            'size_id' => $this->string('size_id')->toString(), 'ssh_key_id' => $this->filled('ssh_key_id') ? $this->string('ssh_key_id')->toString() : null,
            'public_ipv4' => $this->boolean('public_ipv4', true), 'billing_cycle' => $this->string('billing_cycle', 'hourly')->toString(),
            'network_id' => $this->filled('network_id') ? $this->string('network_id')->toString() : null];
    }
}
