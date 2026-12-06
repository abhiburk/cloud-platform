<?php

declare(strict_types=1);

use App\Support\TrustedProxies;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/* Behind the TLS proxy, the customer's address comes from X-Forwarded-For only when the proxy is trusted. */

afterEach(fn () => TrustProxies::flushState());

it('believes forwarded headers only from the trusted proxies', function (?string $trusted, string $remote, string $expected): void {
    config(['app.trusted_proxies' => $trusted]);
    TrustProxies::flushState();
    TrustedProxies::apply();
    $request = Request::create('/', server: ['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']);
    (new TrustProxies)->handle($request, static fn (Request $r) => $r);
    expect($request->ip())->toBe($expected);
})->with([
    'not set: the direct address' => [null, '172.18.0.5', '172.18.0.5'],
    'Docker range: the customer' => ['172.16.0.0/12,10.0.0.0/8', '172.18.0.5', '203.0.113.7'],
    'from outside the range: not believed' => ['172.16.0.0/12', '198.51.100.9', '198.51.100.9'],
]);
