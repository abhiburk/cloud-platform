<?php

declare(strict_types=1);

namespace Modules\Quotas\Application;

use Modules\Quotas\Domain\QuotaResource;

/** Every limitable resource, registered by the module that owns it (in its service provider's boot). */
final class QuotaRegistry
{
    /** @var array<string, QuotaResource> */
    private array $resources = [];

    public function register(QuotaResource $resource): void
    {
        $this->resources[$resource->key] = $resource;
    }

    public function has(string $key): bool
    {
        return isset($this->resources[$key]);
    }

    public function get(string $key): QuotaResource
    {
        return $this->resources[$key] ?? throw new \InvalidArgumentException("Unknown quota resource {$key}.");
    }

    /** @return list<QuotaResource> in display order */
    public function all(): array
    {
        $all = array_values($this->resources);
        usort($all, static fn (QuotaResource $a, QuotaResource $b): int => [$a->sort, $a->key] <=> [$b->sort, $b->key]);

        return $all;
    }
}
