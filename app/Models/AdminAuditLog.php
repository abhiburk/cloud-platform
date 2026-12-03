<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One change staff made in the admin (docs/ADMIN_PLAN.md §7.3). Written by AdminAudit, never edited.
 *
 * @property string $id
 * @property string|null $staff_id
 * @property string|null $staff_name
 * @property 'created'|'updated'|'deleted' $action
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $subject_label
 * @property array<string, array{0: mixed, 1: mixed}> $changes attribute => [old, new]
 * @property CarbonImmutable $created_at
 */
final class AdminAuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
