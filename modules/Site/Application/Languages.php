<?php

declare(strict_types=1);

namespace Modules\Site\Application;

/** The languages customers can choose for their emails (Settings → Languages): English, then those staff offer. */
final readonly class Languages
{
    public function __construct(private Settings $settings) {}

    /** @return array<string, string> code => name, English first */
    public function offered(): array
    {
        $chosen = array_filter((array) $this->settings->get('email.languages'), static fn (mixed $c): bool => is_string($c) && isset(SettingsRegistry::LANGUAGES[$c]));

        return ['en' => 'English', ...array_intersect_key(SettingsRegistry::LANGUAGES, array_flip($chosen))];
    }
}
