<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

/**
 * What an API token may do, on top of its owner's role (a token never does more than the role allows). Write includes
 * read. Members, roles, the organization and tokens themselves stay in the portal: no token reaches them.
 */
enum TokenAbility: string
{
    case ResourcesRead = 'resources:read';
    case ResourcesWrite = 'resources:write';
    case BillingRead = 'billing:read';
    case BillingWrite = 'billing:write';

    /** The role permission the owner needs to hold this ability. */
    public function requires(): Permission
    {
        return match ($this) {
            self::ResourcesRead => Permission::ViewResources,
            self::ResourcesWrite => Permission::ManageResources,
            self::BillingRead => Permission::ViewBilling,
            self::BillingWrite => Permission::ManageBilling,
        };
    }

    /** @param  list<string>  $abilities  a token's abilities */
    public static function allow(array $abilities, Permission $permission): bool
    {
        $any = static fn (self ...$these): bool => array_intersect($abilities, array_map(static fn (self $a): string => $a->value, $these)) !== [];

        return match ($permission) {
            Permission::ViewResources => $any(self::ResourcesRead, self::ResourcesWrite),
            Permission::ManageResources => $any(self::ResourcesWrite),
            Permission::ViewBilling => $any(self::BillingRead, self::BillingWrite),
            Permission::ManageBilling, Permission::ManageBillingDetails => $any(self::BillingWrite),
            default => false,
        };
    }
}
