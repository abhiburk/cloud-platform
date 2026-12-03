<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Models\Staff;

/**
 * A page or resource only for staff whose role sees its menu group (docs/ADMIN_PLAN.md §7.3): hidden from the menu
 * and refused by URL otherwise.
 */
trait GatedByRole
{
    public static function canAccess(): bool
    {
        $staff = auth('staff')->user();
        $group = static::getNavigationGroup();

        return $staff instanceof Staff && $staff->role->sees($group instanceof \UnitEnum ? $group->name : $group);
    }
}
