<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A group of an organization's resources (CloudStack project). Every organization has one default project.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $description
 * @property string|null $purpose one of PURPOSES
 * @property string $icon
 * @property string $color
 * @property string|null $icon_path
 * @property bool $is_default
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 * @property int|null $max_machines no longer used: a project's caps are in project_quotas (docs/QUOTAS.md)
 * @property int|null $max_vcpus
 * @property int|null $max_volume_gb
 * @property int|null $max_networks
 * @property-read Organization $organization
 */
final class Project extends Model
{
    use HasUuids;

    /** Icons a project can wear (Lucide names), and colours (theme-safe names the portal maps to classes). */
    public const array ICONS = ['folder', 'rocket', 'globe', 'server', 'database', 'shopping-cart', 'flask-conical', 'shield', 'code', 'briefcase', 'graduation-cap', 'heart'];

    /** What a project is for: optional, shown as a badge. */
    public const array PURPOSES = ['production', 'staging', 'development', 'testing', 'client', 'personal'];

    public const array COLORS = ['teal', 'blue', 'violet', 'rose', 'amber', 'lime', 'slate'];

    protected $fillable = ['organization_id', 'name', 'description', 'purpose', 'icon', 'color', 'is_default', 'created_by'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
