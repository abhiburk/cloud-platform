<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PortForwardingRuleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'protocol' => ['required', 'in:tcp,udp'],
            'public_start' => ['required', 'integer', 'between:1,65535'],
            /** The last public port of a range; the start port alone when left out. */
            'public_end' => ['nullable', 'integer', 'between:1,65535', 'gte:public_start'],
            /** The first port on the machine; a range keeps the public range's size. */
            'private_start' => ['required', 'integer', 'between:1,65535'],
            /** The last port on the machine: as many ports as the public range (CloudStack maps them one to one); worked out when left out. */
            'private_end' => ['nullable', 'integer', 'between:1,65535', 'gte:private_start'],
            /** A machine on the IP's network. */
            'virtual_machine_id' => ['required', 'uuid'],
        ];
    }

    /** @return array{protocol: 'tcp'|'udp', public_start: int, public_end: int|null, private_start: int, private_end: int|null, virtual_machine_id: string} */
    public function rule(): array
    {
        /** @var 'tcp'|'udp' $protocol */
        $protocol = $this->string('protocol')->toString();

        return ['protocol' => $protocol, 'public_start' => $this->integer('public_start'), 'public_end' => $this->filled('public_end') ? $this->integer('public_end') : null,
            'private_start' => $this->integer('private_start'), 'private_end' => $this->filled('private_end') ? $this->integer('private_end') : null,
            'virtual_machine_id' => $this->string('virtual_machine_id')->toString()];
    }
}
