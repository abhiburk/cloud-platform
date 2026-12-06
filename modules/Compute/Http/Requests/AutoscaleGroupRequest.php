<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Modules\Compute\Domain\AutoscaleGroup;

/** A new autoscale group (docs/MACHINE_AUTOSCALING.md), as CloudStack's form has it. */
final class AutoscaleGroupRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9-]*$/'],
            'project_id' => ['nullable', 'uuid'],
            /** The zone (region). */
            'region_id' => ['required', 'uuid'],
            /** The template its machines are made from (no licence). */
            'image_id' => ['required', 'uuid'],
            /** A fixed compute plan, billed hourly per machine. */
            'size_id' => ['required', 'uuid'],
            /** For plans without a disk (default 30). */
            'boot_disk_gb' => ['nullable', 'integer', 'between:10,1000'],
            /** An isolated network or VPC tier that is ready. */
            'network_id' => ['required', 'uuid'],
            /** An active load balancer on the network's public IPs, without machines: the group fills it. */
            'load_balancer_id' => ['required', 'uuid'],
            'ssh_key_ids' => ['sometimes', 'array', 'max:5'],
            'ssh_key_ids.*' => ['uuid'],
            'affinity_group_ids' => ['sometimes', 'array', 'max:5'],
            'affinity_group_ids.*' => ['uuid'],
            /** Given to each machine at its first boot (cloud-init), as written; up to 32 KB. */
            'user_data' => ['nullable', 'string', 'max:32768'],
            /** Seconds for existing connections to close before a removed machine is expunged. */
            'expunge_grace_seconds' => ['required', 'integer', 'between:0,3600'],
            ...self::bounds(),
        ];
    }

    /** @return array<string, list<string>> size, polling interval and policies: shared with a change */
    public static function bounds(): array
    {
        return [
            /** The group never has fewer machines. */
            'min_members' => ['required', 'integer', 'between:1,'.AutoscaleGroup::MAX_MEMBERS],
            /** The group never has more machines. */
            'max_members' => ['required', 'integer', 'between:1,'.AutoscaleGroup::MAX_MEMBERS, 'gte:min_members'],
            /** How often (seconds) the counters are read. */
            'interval_seconds' => ['required', 'integer', 'between:5,3600'],
            /** At least one ScaleUp and one ScaleDown policy. */
            'policies' => ['required', 'array', 'min:2', 'max:10'],
            'policies.*.action' => ['required', 'in:ScaleUp,ScaleDown'],
            'policies.*.name' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9 _-]*$/'],
            /** Seconds its conditions must hold before it acts. */
            'policies.*.duration_seconds' => ['required', 'integer', 'between:30,86400'],
            /** Seconds it isn't evaluated after it acted (cool down). */
            'policies.*.quiet_seconds' => ['required', 'integer', 'between:0,86400'],
            'policies.*.conditions' => ['required', 'array', 'min:1', 'max:5'],
            'policies.*.conditions.*.counter_id' => ['required', 'string', 'max:64'],
            'policies.*.conditions.*.operator' => ['required', 'in:EQ,GT,LT,GE,LE'],
            'policies.*.conditions.*.threshold' => ['required', 'integer', 'between:0,1000000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use letters, digits and hyphens, starting with a letter or digit.', 'policies.*.name.regex' => 'Use letters, digits, spaces, hyphens and underscores.'];
    }

    /** @return list<array<string, mixed>> */
    public static function policiesFrom(Request $request): array
    {
        return array_values(array_map(static fn (mixed $p): array => (array) $p, (array) $request->input('policies', [])));
    }
}
