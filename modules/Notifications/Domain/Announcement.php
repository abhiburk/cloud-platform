<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Site\Application\StatusPage;

/**
 * A notice staff schedule for customers (docs/PLATFORM_SETTINGS_PLAN.md §7): planned maintenance, an incident or
 * news, for everyone, customers in some regions or some organizations; shown as a banner, in the inbox and by email.
 *
 * @property string $id
 * @property 'maintenance'|'incident'|'info' $kind
 * @property string $title
 * @property string $message
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable $show_from
 * @property 'all'|'regions'|'organizations' $audience
 * @property list<string> $region_ids
 * @property list<string> $organization_ids
 * @property bool $banner
 * @property bool $inbox
 * @property bool $email
 * @property int|null $remind_hours
 * @property 'draft'|'published'|'cancelled' $status
 * @property int $version
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $created_by
 */
final class Announcement extends Model
{
    use HasUuids;

    public const array KINDS = ['maintenance' => 'Planned maintenance', 'incident' => 'Incident', 'info' => 'Information'];

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::saved(static fn () => StatusPage::forget());   // the public status page shows it at once
    }

    protected $attributes = ['region_ids' => '[]', 'organization_ids' => '[]'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'show_from' => 'immutable_datetime', 'published_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime', 'region_ids' => 'array', 'organization_ids' => 'array', 'banner' => 'boolean', 'inbox' => 'boolean', 'email' => 'boolean'];
    }

    /** Draft, Scheduled, In progress, Ended or Cancelled. */
    public function state(): string
    {
        $now = now();

        return match (true) {
            $this->status === 'draft' => 'Draft',
            $this->status === 'cancelled' => 'Cancelled',
            $now->lt($this->starts_at) => 'Scheduled',
            $now->lt($this->ends_at) => 'In progress',
            default => 'Ended',
        };
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind];
    }
}
