<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;

/** The admin home (canvas option B): figures for a period, the work queues, then regions, billing and the catalogue. */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            ToggleButtons::make('period')->hiddenLabel()->inline()->grouped()->default('7')
                ->options(['7' => '7 days', '30' => '30 days', 'month' => 'This month']),
        ])->columns(1);
    }

    public function getColumns(): int|array
    {
        return ['md' => 2, 'xl' => 3];
    }
}
