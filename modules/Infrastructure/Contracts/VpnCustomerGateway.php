<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * The customer's side of a site-to-site VPN (CloudStack's VPN customer gateway): its public address, the networks
 * behind it, the pre-shared key and the IPsec policies, e.g. ike "aes128-sha1;modp1536", esp "aes128-sha1".
 *
 * @param  list<string>  $cidrs
 */
final readonly class VpnCustomerGateway
{
    /** @param  list<string>  $cidrs */
    public function __construct(
        public string $name,
        public string $gateway,
        public array $cidrs,
        #[\SensitiveParameter] public string $presharedKey,
        public string $ikePolicy,
        public string $espPolicy,
        public int $ikeLifetime = 86400,
        public int $espLifetime = 3600,
        public bool $deadPeerDetection = false,
        public string $ikeVersion = 'ike',
        public bool $forceEncapsulation = false,
        public bool $splitConnections = false,
    ) {}
}
