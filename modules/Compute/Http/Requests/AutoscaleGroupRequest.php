<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Modules\Compute\Domain\AutoscaleGroup;

/** A new autoscale group (docs/MACHINE_AUTOSCALING.md). */
final class AutoscaleGroupRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9-]*$/'],
            'project_id' => ['nullable', 'uuid'],
            /** An isolated network or VPC tier that is ready. */
            'network_id' => ['required', 'uuid'],
            /** A public IP of that network without static NAT: the load balancer's address. */
            'public_ip_id' => ['required', 'uuid'],
            'public_port' => ['required', 'integer', 'between:1,65535'],
            'private_port' => ['required', 'integer', 'between:1,65535'],
            'algorithm' => ['sometimes', 'in:roundrobin,leastconn,source'],
            /** A fixed plan, billed hourly per machine. */
            'size_id' => ['required', 'uuid'],
            'image_id' => ['required', 'uuid'],
            'ssh_key_id' => ['nullable', 'uuid'],
            /** For plans without a disk (default 30). */
            'boot_disk_gb' => ['nullable', 'integer', 'between:10,1000'],
            ...self::bounds(),
        ];
    }

    /** @return array<string, list<string>> the size and the rules, shared with a change */
    public static function bounds(): array
    {
        return [
            'min_members' => ['required', 'integer', 'between:1,'.AutoscaleGroup::MAX_MEMBERS],
            'max_members' => ['required', 'integer', 'between:1,'.AutoscaleGroup::MAX_MEMBERS, 'gte:min_members'],
            'scale_up.metric' => ['required', 'in:cpu,memory'],
            'scale_up.threshold' => ['required', 'integer', 'between:1,99'],
            'scale_up.minutes' => ['required', 'integer', 'between:1,60'],
            'scale_down.metric' => ['required', 'in:cpu,memory'],
            'scale_down.threshold' => ['required', 'integer', 'between:1,99', 'lt:scale_up.threshold'],
            'scale_down.minutes' => ['required', 'integer', 'between:1,60'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use letters, digits and hyphens, starting with a letter or digit.', 'scale_down.threshold.lt' => 'Scale down below a lower % than you scale up above.'];
    }

    /** @return array{metric: 'cpu'|'memory', threshold: int, minutes: int} */
    public static function rule(FormRequest|Request $request, string $key): array
    {
        return ['metric' => $request->input("{$key}.metric") === 'memory' ? 'memory' : 'cpu', 'threshold' => (int) $request->input("{$key}.threshold"),
            'minutes' => (int) $request->input("{$key}.minutes")];
    }
}
