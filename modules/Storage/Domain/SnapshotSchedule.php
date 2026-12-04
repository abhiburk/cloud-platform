<?php

declare(strict_types=1);

namespace Modules\Storage\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A volume's recurring snapshots (CloudStack snapshot policy): one per interval, at a time of day in a timezone,
 * keeping the newest `keep`.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $volume_id
 * @property-read Volume $volume
 * @property 'hourly'|'daily'|'weekly'|'monthly' $interval
 * @property int $minute
 * @property int|null $hour
 * @property int|null $day weekly: 1 (Sunday)–7; monthly: 1–28
 * @property string $timezone
 * @property int $keep
 * @property 'active'|'deleted' $status
 * @property string $provider_policy_id
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class SnapshotSchedule extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['minute' => 'integer', 'hour' => 'integer', 'day' => 'integer', 'keep' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Volume, $this> */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }

    /** CloudStack's schedule string: "MM" hourly, "MM:HH" daily, "MM:HH:D" weekly, "MM:HH:DD" monthly. */
    public function cloudSchedule(): string
    {
        $mm = sprintf('%02d', $this->minute);

        return match ($this->interval) {
            'hourly' => $mm,
            'daily' => $mm.':'.sprintf('%02d', (int) $this->hour),
            default => $mm.':'.sprintf('%02d', (int) $this->hour).':'.(int) $this->day,
        };
    }
}
