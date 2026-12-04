<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Compute\Domain\Machine;

/**
 * A security group: a project's firewall in a region for machines on security-group networks (ingress and egress rules).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property string $region_id
 * @property string $name
 * @property string|null $description
 * @property 'ready'|'deleted' $status
 * @property string $provider_group_id
 * @property string|null $provider_account
 * @property string|null $provider_project
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class SecurityGroup extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return HasMany<SecurityGroupRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(SecurityGroupRule::class);
    }

    /** @return BelongsToMany<Machine, $this> */
    public function machines(): BelongsToMany
    {
        return $this->belongsToMany(Machine::class, 'machine_security_groups');
    }
}
