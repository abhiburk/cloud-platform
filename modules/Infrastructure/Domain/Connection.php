<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One installation of a provider (docs/ADMIN_PLAN.md §3): endpoint, keys, the parent domain everything is scoped to,
 * the services it offers, active/inactive, typed and free settings. Regions use it for services.
 *
 * @property string $id
 * @property string $provider_id
 * @property-read Provider $provider
 * @property string $code
 * @property string $name
 * @property string|null $endpoint
 * @property array<string, string>|null $credentials encrypted; never shown again
 * @property string|null $parent_domain_id required for CloudStack: the domain the key works in (root or a domain)
 * @property list<string> $services
 * @property bool $is_active
 * @property bool $simulated development and tests only: the simulated CloudStack answers instead of a real one
 * @property array<string, mixed> $settings the provider's typed settings
 * @property array<string, string> $extra_settings free key => value settings the connector may read
 * @property 'unchecked'|'connected'|'error'|'unsupported' $status health from the last check
 * @property string|null $last_error
 * @property CarbonImmutable|null $last_checked_at
 * @property CarbonImmutable $created_at
 */
final class Connection extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'services' => 'array', 'settings' => 'array', 'extra_settings' => 'array', 'is_active' => 'boolean',
            'simulated' => 'boolean', 'last_checked_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Provider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function offers(string $service): bool
    {
        return in_array($service, $this->services, true);
    }

    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? $this->provider->definition()->setting($key)?->default;
    }
}
