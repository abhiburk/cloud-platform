<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * The proxies in front of the app (TLS proxy, load balancer) whose X-Forwarded-* headers are believed:
 * `TRUSTED_PROXIES` ("*", or addresses and CIDR ranges separated by commas; empty: none). Without it, behind a proxy
 * every request seems to come from the proxy: per-address rate limits are shared by everyone and logs lose the
 * customer's address.
 */
final class TrustedProxies
{
    public static function apply(): void
    {
        $configured = config('app.trusted_proxies');
        $value = is_string($configured) ? trim($configured) : '';
        if ($value === '') {
            return;
        }
        TrustProxies::at($value === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $value)))));
    }
}
