<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A public IP on a network (docs/NETWORKING.md, N2/N3): a machine's own (static NAT, billed with the machine), or an
 * extra one acquired by hand (billed per IP), used for port forwarding.
 *
 * @property bool $source_nat a network's source NAT address (free; not released, no static NAT)
 * @property string $id
 * @property string $organization_id
 * @property string $network_id
 * @property-read Network $network
 * @property string|null $machine_id
 * @property string|null $address
 * @property string|null $provider_ip_id
 * @property 'acquiring'|'ready'|'releasing'|'released'|'failed' $status
 * @property string|null $pending_operation
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $provider_vm_id the machine in the cloud static NAT points it at
 * @property int|null $open_port the sign-in port still to open once it points at the machine
 * @property-read Collection<int, FirewallRule> $firewallRules
 * @property-read Collection<int, PortForwardingRule> $portForwardingRules
 * @property-read Collection<int, LoadBalancer> $loadBalancers
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference null: a machine's own IP, billed with it
 * @property string|null $created_by
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $released_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 */
final class PublicIp extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['source_nat' => 'boolean', 'price_reference' => 'array', 'billed_at' => 'immutable_datetime', 'released_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** An extra IP acquired by hand (billed per IP), not a machine's own. */
    public function isExtra(): bool
    {
        return $this->price_reference !== null;
    }

    /** Takes port forwarding and load balancers: an extra IP not pointed at a machine, or a network's source NAT address. */
    public function takesRules(): bool
    {
        return ($this->isExtra() || $this->source_nat) && $this->machine_id === null;
    }

    /** @return HasMany<LoadBalancer, $this> */
    public function loadBalancers(): HasMany
    {
        return $this->hasMany(LoadBalancer::class);
    }

    /** @return HasMany<PortForwardingRule, $this> */
    public function portForwardingRules(): HasMany
    {
        return $this->hasMany(PortForwardingRule::class);
    }

    /** @return HasMany<FirewallRule, $this> */
    public function firewallRules(): HasMany
    {
        return $this->hasMany(FirewallRule::class);
    }
}
