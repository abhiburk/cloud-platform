<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A VPC's network ACL list (as CloudStack): named rules its tiers use. Created and deleted by jobs.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $vpc_id
 * @property-read Vpc $vpc
 * @property string $name
 * @property string|null $description
 * @property 'creating'|'ready'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_acl_list_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class NetworkAclList extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Vpc, $this> */
    public function vpc(): BelongsTo
    {
        return $this->belongsTo(Vpc::class);
    }

    /** @return HasMany<NetworkAclRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(NetworkAclRule::class, 'acl_list_id');
    }
}
