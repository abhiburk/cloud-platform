<?php

declare(strict_types=1);

namespace Modules\Storage\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Storage\Application\Volumes;

/** A new volume: a name, a region, a size in GB, how it is billed, and optionally a machine to attach it to. */
final class VolumeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'region_id' => ['required', 'uuid'],
            /** A custom size; or leave it out and choose a plan (volume_plan_id). */
            'size_gb' => ['required_without:volume_plan_id', 'nullable', 'integer', 'min:'.Volumes::MIN_GB, 'max:'.Volumes::MAX_GB],
            /** A volume plan: a fixed size of a storage class (the catalog's storage_classes.plans). */
            'volume_plan_id' => ['nullable', 'uuid'],
            /** The storage class (SSD, HDD…); the region's first one when left out. */
            'storage_class_id' => ['nullable', 'uuid'],
            'billing_cycle' => ['sometimes', BillingCycle::rule()],
            'coupon' => ['nullable', 'string', 'max:50'],
            /** Yearly billing collected in 12 monthly instalments (a one-year commitment). */
            'paid_monthly' => ['sometimes', 'boolean'],
            'project_id' => ['nullable', 'uuid'],
            'virtual_machine_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like data-01.'];
    }

    /** @return array{name: string, region_id: string, size_gb: int, billing_cycle: string, paid_monthly: bool, virtual_machine_id: string|null, storage_class_id: string|null, volume_plan_id: string|null} */
    public function volume(): array
    {
        return ['name' => $this->string('name')->toString(), 'region_id' => $this->string('region_id')->toString(), 'size_gb' => $this->integer('size_gb'),
            'billing_cycle' => $this->string('billing_cycle', 'hourly')->toString(), 'paid_monthly' => $this->boolean('paid_monthly'),
            'virtual_machine_id' => $this->filled('virtual_machine_id') ? $this->string('virtual_machine_id')->toString() : null,
            'storage_class_id' => $this->filled('storage_class_id') ? $this->string('storage_class_id')->toString() : null,
            'volume_plan_id' => $this->filled('volume_plan_id') ? $this->string('volume_plan_id')->toString() : null];
    }
}
