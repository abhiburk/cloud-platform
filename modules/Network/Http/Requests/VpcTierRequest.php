<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A tier in a VPC (docs/NETWORKING.md, VPCs). */
final class VpcTierRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            /** Inside the VPC's range; the next free /24 when left out. Or give gateway + netmask (as CloudStack). */
            'cidr' => ['nullable', 'string', 'max:18', 'prohibits:netmask'],
            /** The tier's router address, e.g. 10.10.1.1 (with netmask; the range's first address when left out). */
            'gateway' => ['nullable', 'required_with:netmask', 'ip', 'ipv4'],
            /** The tier's netmask, e.g. 255.255.255.0 (/16 to /28). */
            'netmask' => ['nullable', 'required_with:gateway', 'ip', 'ipv4'],
            /** One of the VPC's ACL lists, default_allow (when left out) or default_deny. */
            'acl_list_id' => ['nullable', 'string', 'max:40'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web.'];
    }

    /** @return array{name: string, cidr: string|null, gateway: string|null, netmask: string|null, acl_list_id: string|null} */
    public function tier(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? $this->string($key)->trim()->toString() : null;

        return ['name' => $this->string('name')->toString(), 'cidr' => $text('cidr'), 'gateway' => $text('gateway'), 'netmask' => $text('netmask'), 'acl_list_id' => $text('acl_list_id')];
    }
}
