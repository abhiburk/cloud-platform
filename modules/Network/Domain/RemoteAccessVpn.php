<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Remote access VPN (L2TP/IPsec) on a network's or VPC's source NAT address: the organization's VPN users sign in with
 * the pre-shared key (encrypted here) and get an address from its range.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $network_id
 * @property-read Network|null $network
 * @property string|null $vpc_id
 * @property-read Vpc|null $vpc
 * @property 'creating'|'ready'|'deleting'|'deleted'|'failed' $status
 * @property string $provider_ip_id
 * @property string|null $public_ip
 * @property string|null $ip_range
 * @property string|null $preshared_key
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class RemoteAccessVpn extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['preshared_key'];

    protected function casts(): array
    {
        return ['preshared_key' => 'encrypted', 'price_reference' => 'array', 'ready_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime',
            'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** @return BelongsTo<Vpc, $this> */
    public function vpc(): BelongsTo
    {
        return $this->belongsTo(Vpc::class);
    }

    public function regionId(): string
    {
        return (string) ($this->network->region_id ?? $this->vpc?->region_id);
    }
}
