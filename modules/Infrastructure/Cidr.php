<?php

declare(strict_types=1);

namespace Modules\Infrastructure;

/** IPv4 ranges for guest networks: private (RFC 1918) only, /16 to /28, as CloudStack's isolated networks accept. */
final class Cidr
{
    /**
     * A private network from /16 to /28, as [network address, prefix length] (host bits cleared); null when not one.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function parse(string $cidr): ?array
    {
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#D', trim($cidr), $m) !== 1 || ($ip = ip2long($m[1])) === false) {
            return null;
        }
        $bits = (int) $m[2];
        if ($bits < 16 || $bits > 28) {
            return null;
        }
        $base = $ip & (-1 << (32 - $bits)) & 0xFFFFFFFF;
        foreach ([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16]] as [$net, $len]) {
            if (($base & (-1 << (32 - $len)) & 0xFFFFFFFF) === ip2long($net)) {
                return [$base, $bits];
            }
        }

        return null;
    }

    /**
     * Whether two parsed ranges share any address.
     *
     * @param  array{0: int, 1: int}|null  $a
     * @param  array{0: int, 1: int}|null  $b
     */
    public static function overlaps(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        $mask = (-1 << (32 - min($a[1], $b[1]))) & 0xFFFFFFFF;

        return ($a[0] & $mask) === ($b[0] & $mask);
    }
}
