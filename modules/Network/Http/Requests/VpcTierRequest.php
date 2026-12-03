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
            /** Inside the VPC's range; the next free /24 when left out. */
            'cidr' => ['nullable', 'string', 'max:18'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web.'];
    }

    /** @return array{name: string, cidr: string|null} */
    public function tier(): array
    {
        return ['name' => $this->string('name')->toString(), 'cidr' => $this->filled('cidr') ? $this->string('cidr')->trim()->toString() : null];
    }
}
