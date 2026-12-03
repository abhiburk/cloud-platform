<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Providers;

/**
 * What a provider is, in code (docs/ADMIN_PLAN.md §3): the services its connections can offer, the credentials they
 * need, whether a parent domain is required, its typed settings, and whether a connector exists in this release.
 */
final readonly class ProviderDefinition
{
    /**
     * @param  array<string, string>  $services  code => label
     * @param  array<string, string>  $credentials  key => label
     * @param  list<Setting>  $settings
     */
    public function __construct(
        public array $services,
        public array $credentials,
        public bool $requiresParentDomain,
        public string $placeLabel,
        public array $settings,
        public bool $hasConnector,
    ) {}

    public function setting(string $key): ?Setting
    {
        foreach ($this->settings as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }
}
