<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class NetworkAclRuleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Rules apply in number order; the next free multiple of 10 when left out (the automatic outbound rule is 1000). */
            'number' => ['nullable', 'integer', 'between:1,9999'],
            'protocol' => ['required', 'in:tcp,udp,icmp,all'],
            'start_port' => ['required_if:protocol,tcp,udp', 'prohibited_if:protocol,icmp,all', 'nullable', 'integer', 'between:1,65535'],
            'end_port' => ['nullable', 'prohibited_if:protocol,icmp,all', 'integer', 'between:1,65535', 'gte:start_port'],
            /** Where traffic comes from (ingress) or goes to (egress); anywhere when left out. Another tier's range allows traffic between tiers. */
            'cidrs' => ['sometimes', 'array', 'min:1', 'max:20'],
            'cidrs.*' => ['string', 'max:18', function (string $attribute, mixed $value, Closure $fail): void {
                [$ip, $bits] = array_pad(explode('/', (string) $value, 2), 2, '32');
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || ! ctype_digit($bits) || (int) $bits > 32) {
                    $fail('Use an IPv4 address or range, like 10.1.2.0/24.');
                }
            }],
            'action' => ['sometimes', 'in:allow,deny'],
            'direction' => ['sometimes', 'in:ingress,egress'],
            /** ICMP only: the message type and code (-1 or left out: any), e.g. 8 / 0 for ping. */
            'icmp_type' => ['nullable', 'prohibited_unless:protocol,icmp', 'integer', 'between:-1,255'],
            'icmp_code' => ['nullable', 'prohibited_unless:protocol,icmp', 'integer', 'between:-1,255'],
            /** Why the rule exists (a note for your team). */
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array{number: int|null, protocol: 'tcp'|'udp'|'icmp'|'all', start_port: int|null, end_port: int|null, cidrs: list<string>, action: 'allow'|'deny', direction: 'ingress'|'egress', icmp_type: int|null, icmp_code: int|null, reason: string|null} */
    public function rule(): array
    {
        /** @var 'tcp'|'udp'|'icmp'|'all' $protocol */
        $protocol = $this->string('protocol')->toString();
        /** @var 'allow'|'deny' $action */
        $action = $this->string('action', 'allow')->toString();
        /** @var 'ingress'|'egress' $direction */
        $direction = $this->string('direction', 'ingress')->toString();

        return ['number' => $this->filled('number') ? $this->integer('number') : null, 'protocol' => $protocol,
            'start_port' => $this->filled('start_port') ? $this->integer('start_port') : null, 'end_port' => $this->filled('end_port') ? $this->integer('end_port') : null,
            'cidrs' => array_values(array_unique(array_map(static fn (mixed $c): string => str_contains((string) $c, '/') ? (string) $c : $c.'/32', (array) $this->input('cidrs', ['0.0.0.0/0'])))),
            'action' => $action, 'direction' => $direction, 'icmp_type' => $this->filled('icmp_type') ? $this->integer('icmp_type') : null,
            'icmp_code' => $this->filled('icmp_code') ? $this->integer('icmp_code') : null, 'reason' => $this->filled('reason') ? $this->string('reason')->trim()->toString() : null];
    }
}
