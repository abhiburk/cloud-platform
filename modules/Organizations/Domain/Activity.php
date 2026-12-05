<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * One thing a person did in an organization (Organization → Activity): who, what, to which item, what changed.
 * Written by ActivityLog, never edited; kept for a year.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $user_id
 * @property 'user'|'token'|'staff' $actor_type
 * @property string $actor_name
 * @property 'created'|'changed'|'deleted' $action
 * @property string $subject_type
 * @property string $subject_id
 * @property string $subject_label
 * @property array<string, array{0: mixed, 1: mixed}> $changes
 * @property string|null $ip
 * @property CarbonImmutable $created_at
 */
final class Activity extends Model
{
    use HasUuids;
    use Prunable;

    public const UPDATED_AT = null;

    protected $table = 'organization_activity';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'immutable_datetime'];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<', now()->subYear());
    }
}
