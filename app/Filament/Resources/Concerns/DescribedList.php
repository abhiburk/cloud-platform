<?php

declare(strict_types=1);

namespace App\Filament\Resources\Concerns;

/** A list page's one-line description under its title, from its resource's DESCRIPTION (as in CloudBill's admin). */
trait DescribedList
{
    public function getSubheading(): ?string
    {
        $resource = static::getResource();

        return defined("{$resource}::DESCRIPTION") ? (string) constant("{$resource}::DESCRIPTION") : null;
    }
}
