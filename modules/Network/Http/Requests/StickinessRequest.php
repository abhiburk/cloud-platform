<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A load balancer's sticky sessions, as CloudStack's "Configure sticky policy": none, a load balancer cookie, the
 * application's own cookie, or the client's address.
 */
final class StickinessRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** none turns stickiness off. */
            'method' => ['required', 'in:none,LbCookie,AppCookie,SourceBased'],
            /** The cookie to follow (AppCookie) or to set (LbCookie; the balancer picks one when left out). */
            'cookie_name' => ['required_if:method,AppCookie', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            /** AppCookie: how long a session is remembered, like 3h or 30m. */
            'holdtime' => ['nullable', 'string', 'regex:/^\d{1,6}[smhd]?$/'],
            /** SourceBased: how long a client stays on its machine, like 30m. */
            'expire' => ['nullable', 'string', 'regex:/^\d{1,6}[smhd]?$/'],
            /** SourceBased: how many clients are remembered, like 200k. */
            'table_size' => ['nullable', 'string', 'regex:/^\d{1,7}[kmg]?$/i'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['holdtime.regex' => 'Use a number with s, m, h or d, like 3h.', 'expire.regex' => 'Use a number with s, m, h or d, like 30m.', 'table_size.regex' => 'Use a number, optionally with k, like 200k.',
            'cookie_name.regex' => 'Use letters, numbers, dots, dashes and underscores.'];
    }

    /** @return array{method: 'LbCookie'|'AppCookie'|'SourceBased', params: array<string, string>}|null */
    public function policy(): ?array
    {
        /** @var 'none'|'LbCookie'|'AppCookie'|'SourceBased' $method */
        $method = $this->string('method')->toString();
        $params = match ($method) {
            'LbCookie' => ['cookie-name' => $this->string('cookie_name')->toString()],
            'AppCookie' => ['cookie-name' => $this->string('cookie_name')->toString(), 'holdtime' => $this->string('holdtime')->toString()],
            'SourceBased' => ['expire' => $this->string('expire')->toString(), 'tablesize' => $this->string('table_size')->toString()],
            default => [],
        };

        return $method === 'none' ? null : ['method' => $method, 'params' => array_filter($params, static fn (string $v): bool => $v !== '')];
    }
}
