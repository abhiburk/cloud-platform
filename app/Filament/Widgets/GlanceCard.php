<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;

/** A small "at a glance" card on the dashboard: a heading, label/value rows and an optional link. */
abstract class GlanceCard extends Widget
{
    protected string $view = 'filament.widgets.glance-card';

    /** @return array{icon?: string, heading: string, description: string|null, link: array{label: string, url: string, external: bool}|null, rows: list<array<string, mixed>>, note: string|null, empty?: string} */
    abstract protected function card(): array;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return $this->card();
    }
}
