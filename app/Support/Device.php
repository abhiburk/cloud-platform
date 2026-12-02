<?php

declare(strict_types=1);

namespace App\Support;

/** "Chrome on macOS" from a user agent: browser and system only (never a version, so updates aren't "new devices"). */
final class Device
{
    public static function label(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge', str_contains($agent, 'OPR/') => 'Opera', str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome', str_contains($agent, 'Safari/') => 'Safari', default => 'A browser',
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS', str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Mac OS X') => 'macOS', str_contains($agent, 'Windows') => 'Windows', str_contains($agent, 'Linux') => 'Linux', default => null,
        };

        return $system === null ? $browser : "{$browser} on {$system}";
    }
}
