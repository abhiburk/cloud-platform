<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class FirewallRuleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'protocol' => ['required', 'in:tcp,udp,icmp'],
            /** Required for TCP and UDP; ICMP has no ports. */
            'start_port' => ['required_unless:protocol,icmp', 'prohibited_if:protocol,icmp', 'nullable', 'integer', 'between:1,65535'],
            /** The last port of a range; the start port alone when left out. */
            'end_port' => ['nullable', 'prohibited_if:protocol,icmp', 'integer', 'between:1,65535', 'gte:start_port'],
            /** Where the traffic may come from (IPv4 ranges); anywhere (0.0.0.0/0) when left out. */
            'cidrs' => ['sometimes', 'array', 'min:1', 'max:20'],
            'cidrs.*' => ['string', 'max:18', function (string $attribute, mixed $value, Closure $fail): void {
                [$ip, $bits] = array_pad(explode('/', (string) $value, 2), 2, '32');
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || ! ctype_digit($bits) || (int) $bits > 32) {
                    $fail('Use an IPv4 address or range, like 203.0.113.7 or 203.0.113.0/24.');
                }
            }],
        ];
    }

    /** @return array{protocol: 'tcp'|'udp'|'icmp', start_port: int|null, end_port: int|null, cidrs: list<string>} */
    public function rule(): array
    {
        /** @var 'tcp'|'udp'|'icmp' $protocol */
        $protocol = $this->string('protocol')->toString();
        $cidrs = array_values(array_unique(array_map(static fn (mixed $c): string => str_contains((string) $c, '/') ? (string) $c : $c.'/32', (array) $this->input('cidrs', ['0.0.0.0/0']))));

        return ['protocol' => $protocol, 'start_port' => $this->filled('start_port') ? $this->integer('start_port') : null,
            'end_port' => $this->filled('end_port') ? $this->integer('end_port') : null, 'cidrs' => $cidrs];
    }
}
