<?php

declare(strict_types=1);

namespace Modules\Marketplace\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One saved version of an app's startup script; never changed (a new save is a new version).
 *
 * @property string $id
 * @property string $marketplace_app_id
 * @property int $version
 * @property string $script
 * @property string $script_sha256
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
class AppVersion extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'marketplace_app_versions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['version' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
