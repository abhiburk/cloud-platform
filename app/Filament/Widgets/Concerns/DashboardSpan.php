<?php

declare(strict_types=1);

namespace App\Filament\Widgets\Concerns;

/**
 * Dashboard rows without gaps (6 columns): the cards of a row share it equally among those the staff member's role
 * shows. Row 2: Needs attention, Ready to sell. Row 3: Billing, Regions, Cloud health.
 */
trait DashboardSpan
{
    /** @return list<class-string> the cards of this card's row, in order */
    abstract protected static function row(): array;

    public function getColumnSpan(): int|string|array
    {
        $shown = count(array_filter(static::row(), static fn (string $card): bool => $card::canView()));

        return ['default' => 1, 'xl' => intdiv(6, max(1, $shown))];
    }
}
