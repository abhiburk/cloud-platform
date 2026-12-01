<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Compute\Application\MachineMetrics;

/** The time range a machine's charts cover. */
final class MachineMetricsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['range' => ['sometimes', 'string', Rule::in(array_keys(MachineMetrics::RANGES))]];
    }

    public function range(): string
    {
        return $this->string('range', '24h')->toString();
    }
}
