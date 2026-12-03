<?php

declare(strict_types=1);

namespace Modules\Marketplace\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Domain\Extra;

/**
 * A marketplace app: a ready machine made by staff (an image plus a startup script run on first boot).
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $summary
 * @property string|null $description
 * @property string $category
 * @property string|null $logo_path
 * @property int|null $min_vcpus
 * @property int|null $min_memory_mb
 * @property int|null $min_disk_gb
 * @property bool $needs_public_ip
 * @property list<array{port: int, protocol: string, purpose: string}> $ports
 * @property int|null $install_minutes
 * @property string|null $after_install
 * @property bool $is_enabled
 * @property int $sort
 * @property string|null $addon_extra_id a paid add-on suggested with it (docs/ADDONS.md)
 * @property-read Extra|null $addon
 * @property CarbonImmutable $created_at
 * @property-read Collection<int, AppVersion> $versions
 */
class App extends Model
{
    use HasUuids;

    protected $table = 'marketplace_apps';

    protected $guarded = [];

    public const array CATEGORIES = ['control_panels' => 'Control panels', 'cms' => 'Websites & CMS', 'developer' => 'Developer tools', 'databases' => 'Databases',
        'ecommerce' => 'E-commerce', 'security' => 'Security', 'other' => 'Other'];

    /** @return HasMany<AppVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(AppVersion::class, 'marketplace_app_id');
    }

    public function latestVersion(): ?AppVersion
    {
        return $this->versions()->orderByDesc('version')->first();
    }

    /** @return list<string> catalogue image names it runs on */
    public function imageNames(): array
    {
        return array_values(array_map('strval', DB::table('marketplace_app_images')->where('marketplace_app_id', $this->id)->orderBy('image_name')->pluck('image_name')->all()));
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path === null ? null : Storage::disk('public')->url($this->logo_path);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ports' => 'array', 'needs_public_ip' => 'boolean', 'is_enabled' => 'boolean', 'min_vcpus' => 'integer', 'min_memory_mb' => 'integer',
            'min_disk_gb' => 'integer', 'install_minutes' => 'integer', 'sort' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Extra, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(Extra::class, 'addon_extra_id');
    }
}
