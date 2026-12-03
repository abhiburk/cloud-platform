<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Infrastructure\Providers\Definitions;
use Modules\Infrastructure\Providers\ProviderDefinition;

/**
 * A kind of cloud we have (or will have) a connector for (docs/ADMIN_PLAN.md §3). Seeded; staff enable, rename and
 * set the logo. What it can do is in its definition (code).
 *
 * @property string $id
 * @property string $code cloudstack, proxmox, openstack, ceph
 * @property string $name
 * @property string|null $description
 * @property string|null $logo_path
 * @property bool $is_enabled
 * @property int $sort
 * @property CarbonImmutable $created_at
 */
final class Provider extends Model
{
    use HasUuids;

    protected $table = 'cloud_providers';

    protected $guarded = ['id', 'code'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'sort' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    public function definition(): ProviderDefinition
    {
        return Definitions::of($this->code);
    }
}
