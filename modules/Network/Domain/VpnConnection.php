<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A site-to-site VPN connection: a VPC's VPN gateway to a customer gateway. Billed per hour from creation to deletion
 * when the tenant prices it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $vpc_id
 * @property-read Vpc $vpc
 * @property string $vpn_gateway_id
 * @property-read VpnGateway $gateway
 * @property string $customer_gateway_id
 * @property-read VpnCustomerGateway $customerGateway
 * @property bool $passive
 * @property 'creating'|'pending'|'connected'|'disconnected'|'error'|'resetting'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_connection_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class VpnConnection extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['passive' => 'boolean', 'price_reference' => 'array', 'billed_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Vpc, $this> */
    public function vpc(): BelongsTo
    {
        return $this->belongsTo(Vpc::class);
    }

    /** @return BelongsTo<VpnGateway, $this> */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(VpnGateway::class, 'vpn_gateway_id');
    }

    /** @return BelongsTo<VpnCustomerGateway, $this> */
    public function customerGateway(): BelongsTo
    {
        return $this->belongsTo(VpnCustomerGateway::class, 'customer_gateway_id');
    }
}
