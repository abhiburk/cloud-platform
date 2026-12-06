<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LoadBalancerRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            /** roundrobin (in turn), leastconn (the least busy) or source (the same client to the same machine). */
            'algorithm' => ['sometimes', 'in:roundrobin,leastconn,source'],
            'protocol' => ['sometimes', 'in:tcp,udp'],
            'public_port' => ['required', 'integer', 'between:1,65535'],
            /** The port on the machines; the public port when left out. */
            'private_port' => ['nullable', 'integer', 'between:1,65535'],
            /** Machines on the IP's network. */
            /** None is fine: an autoscale group can fill it (docs/MACHINE_AUTOSCALING.md). */
            'virtual_machine_ids' => ['present', 'array', 'max:20'],
            'virtual_machine_ids.*' => ['uuid', 'distinct'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web.'];
    }

    /** @return array{name: string, algorithm: 'roundrobin'|'leastconn'|'source', protocol: 'tcp'|'udp', public_port: int, private_port: int, virtual_machine_ids: list<string>} */
    public function balancer(): array
    {
        /** @var 'roundrobin'|'leastconn'|'source' $algorithm */
        $algorithm = $this->string('algorithm', 'roundrobin')->toString();
        /** @var 'tcp'|'udp' $protocol */
        $protocol = $this->string('protocol', 'tcp')->toString();

        return ['name' => $this->string('name')->toString(), 'algorithm' => $algorithm, 'protocol' => $protocol, 'public_port' => $this->integer('public_port'),
            'private_port' => $this->filled('private_port') ? $this->integer('private_port') : $this->integer('public_port'),
            'virtual_machine_ids' => array_values(array_map('strval', (array) $this->input('virtual_machine_ids')))];
    }
}
