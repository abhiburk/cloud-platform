<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The customer's side of a site-to-site VPN in a region: their gateway's public address, the networks behind it, the
 * pre-shared key (encrypted, never shown again) and the IPsec policies.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $region_id
 * @property string $name
 * @property string $gateway
 * @property list<string> $cidrs
 * @property string $preshared_key
 * @property string $ike_policy
 * @property string $esp_policy
 * @property int $ike_lifetime
 * @property int $esp_lifetime
 * @property bool $dead_peer_detection
 * @property 'ike'|'ikev1'|'ikev2' $ike_version
 * @property bool $force_encapsulation
 * @property bool $split_connections
 * @property 'creating'|'ready'|'updating'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_customer_gateway_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class VpnCustomerGateway extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['preshared_key'];

    protected function casts(): array
    {
        return ['cidrs' => 'array', 'preshared_key' => 'encrypted', 'ike_lifetime' => 'integer', 'esp_lifetime' => 'integer', 'dead_peer_detection' => 'boolean', 'force_encapsulation' => 'boolean', 'split_connections' => 'boolean',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
