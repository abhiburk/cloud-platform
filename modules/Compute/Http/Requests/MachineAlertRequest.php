<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Compute\Domain\MachineAlertRule;

/** An alert on a machine's metric (docs/MACHINE_ALERTS.md). */
final class MachineAlertRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** cpu, memory, disk (boot disk used) or network_out (outbound traffic). */
            'metric' => ['required', 'in:'.implode(',', array_keys(MachineAlertRule::METRICS))],
            /** Above this: a percentage (1–99), or Mbps for network_out. */
            'threshold' => ['required', 'numeric', 'gt:0', 'max:100000'],
            /** For this many minutes: 5, 10, 15, 30 or 60. */
            'duration_minutes' => ['required', 'integer', 'in:'.implode(',', MachineAlertRule::DURATIONS)],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array{metric: string, threshold: float, duration_minutes: int, is_enabled: bool} */
    public function rule(): array
    {
        return ['metric' => $this->string('metric')->toString(), 'threshold' => $this->float('threshold'), 'duration_minutes' => $this->integer('duration_minutes'),
            'is_enabled' => $this->boolean('is_enabled', true)];
    }
}
