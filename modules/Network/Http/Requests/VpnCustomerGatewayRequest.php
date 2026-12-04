<?php

declare(strict_types=1);

namespace Modules\Network\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The customer's side of a site-to-site VPN (CloudStack's "Add VPN customer gateway"). */
final class VpnCustomerGatewayRequest extends FormRequest
{
    private const string POLICY = '/^(aes128|aes192|aes256|3des)-(sha1|sha256|sha384|sha512|md5)(;modp(1024|1536|2048|3072|4096|6144|8192))?$/';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'region_id' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'uuid'],
            'name' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$/D'],
            /** The public IPv4 address of the customer's VPN device. */
            'gateway' => ['required', 'ip', 'ipv4'],
            /** The networks behind it, e.g. ["192.168.10.0/24"]. */
            'cidrs' => ['required', 'array', 'min:1', 'max:20'],
            'cidrs.*' => ['string', 'max:18', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! preg_match('#^(\d{1,3}\.){3}\d{1,3}/([0-9]|[12]\d|3[0-2])$#', $value)) {
                    $fail('Use an IPv4 range like 192.168.10.0/24.');
                }
            }],
            /** Shared with the other side; at least 8 characters. Never shown again. */
            'preshared_key' => [$this->isMethod('POST') ? 'required' : 'nullable', 'string', 'min:8', 'max:128', 'not_regex:/["\r\n]/'],
            /** IKE (phase 1): encryption-hash;DH group, e.g. aes128-sha1;modp1536. */
            'ike_policy' => ['sometimes', 'string', 'regex:'.self::POLICY],
            /** ESP (phase 2): encryption-hash, optionally ;PFS group, e.g. aes128-sha1. */
            'esp_policy' => ['sometimes', 'string', 'regex:'.self::POLICY],
            'ike_lifetime' => ['sometimes', 'integer', 'between:600,86400'],
            'esp_lifetime' => ['sometimes', 'integer', 'between:300,86400'],
            'dead_peer_detection' => ['sometimes', 'boolean'],
            'ike_version' => ['sometimes', 'in:ike,ikev1,ikev2'],
            /** Force NAT-traversal encapsulation (the other side is behind NAT). */
            'force_encapsulation' => ['sometimes', 'boolean'],
            /** IKEv2 only: one connection per network behind the other side. */
            'split_connections' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.regex' => 'Use lowercase letters, numbers and hyphens, like office.', 'preshared_key.not_regex' => 'The key can\'t contain double quotes or line breaks.', 'ike_policy.regex' => 'Like aes128-sha1;modp1536.', 'esp_policy.regex' => 'Like aes128-sha1, or aes128-sha1;modp1536.'];
    }

    /** @return array{name: string, gateway: string, cidrs: list<string>, preshared_key: string|null, ike_policy: string, esp_policy: string, ike_lifetime: int, esp_lifetime: int, dead_peer_detection: bool, ike_version: 'ike'|'ikev1'|'ikev2', force_encapsulation: bool, split_connections: bool} the key: null on an update that keeps it */
    public function gateway(): array
    {
        /** @var 'ike'|'ikev1'|'ikev2' $version */
        $version = $this->string('ike_version', 'ike')->toString();

        return ['name' => $this->string('name')->toString(), 'gateway' => $this->string('gateway')->toString(), 'cidrs' => array_values(array_unique(array_map('strval', (array) $this->input('cidrs')))),
            'preshared_key' => $this->filled('preshared_key') ? $this->string('preshared_key')->toString() : null, 'ike_policy' => $this->string('ike_policy', 'aes128-sha1;modp1536')->toString(),
            'esp_policy' => $this->string('esp_policy', 'aes128-sha1')->toString(), 'ike_lifetime' => $this->integer('ike_lifetime', 86400), 'esp_lifetime' => $this->integer('esp_lifetime', 3600),
            'dead_peer_detection' => $this->boolean('dead_peer_detection'), 'ike_version' => $version, 'force_encapsulation' => $this->boolean('force_encapsulation'),
            'split_connections' => $version === 'ikev2' && $this->boolean('split_connections')];
    }
}
