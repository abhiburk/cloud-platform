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
 * A public IP on a network (docs/NETWORKING.md, N2), pointed at a machine by static NAT. Billed with the machine.
 *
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
 * @property CarbonImmutable $created_at
 */
final class PublicIp extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** @return HasMany<FirewallRule, $this> */
    public function firewallRules(): HasMany
    {
        return $this->hasMany(FirewallRule::class);
    }
}
