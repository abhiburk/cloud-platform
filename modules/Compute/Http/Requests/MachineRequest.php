<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Catalog\Domain\BillingCycle;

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
            /** A custom plan: the vCPU and memory (GB) chosen, within its limits (docs/CUSTOM_COMPUTE.md). */
            'cpu' => ['nullable', 'integer', 'between:1,512'],
            'memory_gb' => ['nullable', 'integer', 'between:1,4096'],
            'ssh_key_id' => ['nullable', 'uuid'],
            'public_ipv4' => ['boolean'],
            'billing_cycle' => ['sometimes', BillingCycle::rule()],
            'coupon' => ['nullable', 'string', 'max:50'],
            /** Yearly billing collected in 12 monthly instalments (a one-year commitment). */
            'paid_monthly' => ['sometimes', 'boolean'],
            'network_id' => ['nullable', 'uuid'],
            /** Join a shared network instead (a network type of kind shared, offered in the region). */
            'shared_network_type_id' => ['nullable', 'uuid'],
            'app_id' => ['nullable', 'uuid'],
            /** Add-on codes (docs/ADDONS.md), billed with the machine. */
            'addons' => ['sometimes', 'array', 'max:10'],
            'addons.*' => ['string', 'max:60'],
            /** Security groups, on a network with them (none: the cloud's default group). */
            'security_group_ids' => ['sometimes', 'array', 'max:10'],
            'security_group_ids.*' => ['uuid'],
            'project_id' => ['nullable', 'uuid'],
            'boot_disk_gb' => ['nullable', 'integer', 'between:1,2000'],
            'volumes' => ['sometimes', 'array', 'max:'.config()->integer('platform.compute.max_volumes_with_machine')],
            'volumes.*' => ['integer', 'between:10,2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web-prod-01.'];
    }

    /** @return array{name: string, region_id: string, image_id: string, size_id: string, cpu: int|null, memory_gb: int|null, ssh_key_id: string|null, public_ipv4: bool, billing_cycle: string, paid_monthly: bool, network_id: string|null, shared_network_type_id: string|null, boot_disk_gb: int|null, volumes: list<int>, app_id: string|null, addons: list<string>} */
    public function machine(): array
    {
        return ['name' => $this->string('name')->toString(), 'region_id' => $this->string('region_id')->toString(), 'image_id' => $this->string('image_id')->toString(),
            'size_id' => $this->string('size_id')->toString(), 'ssh_key_id' => $this->filled('ssh_key_id') ? $this->string('ssh_key_id')->toString() : null,
            'public_ipv4' => $this->boolean('public_ipv4', true), 'billing_cycle' => $this->string('billing_cycle', 'hourly')->toString(), 'paid_monthly' => $this->boolean('paid_monthly'),
            'network_id' => $this->filled('network_id') ? $this->string('network_id')->toString() : null,
            'shared_network_type_id' => $this->filled('shared_network_type_id') ? $this->string('shared_network_type_id')->toString() : null,
            'boot_disk_gb' => $this->filled('boot_disk_gb') ? $this->integer('boot_disk_gb') : null,
            'cpu' => $this->filled('cpu') ? $this->integer('cpu') : null, 'memory_gb' => $this->filled('memory_gb') ? $this->integer('memory_gb') : null,
            'volumes' => array_values(array_map('intval', (array) $this->input('volumes', []))),
            'app_id' => $this->filled('app_id') ? $this->string('app_id')->toString() : null,
            'addons' => array_values(array_map('strval', (array) $this->input('addons', []))),
            'security_group_ids' => array_values(array_map('strval', (array) $this->input('security_group_ids', [])))];
    }
}
