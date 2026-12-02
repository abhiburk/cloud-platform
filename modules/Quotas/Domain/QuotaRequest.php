<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Organizations\Domain\Organization;

/**
 * A customer asking for a higher limit; staff approve (it becomes an override) or decline.
 *
 * @property string $id
 * @property string $organization_id
 * @property-read Organization $organization
 * @property string|null $requested_by
 * @property-read User|null $requester
 * @property string $resource
 * @property string|null $region_id
 * @property int|null $current_limit
 * @property int $requested_limit
 * @property string $reason
 * @property string $status pending, approved, declined or withdrawn
 * @property string|null $decision_note
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable $created_at
 */
class QuotaRequest extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['current_limit' => 'integer', 'requested_limit' => 'integer', 'decided_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
