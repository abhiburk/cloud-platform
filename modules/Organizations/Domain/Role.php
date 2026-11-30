<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

/**
 * A member's role (design pack §6):
 * owner — everything, the only one who can hand over ownership; admin — resources, billing, members; billing — invoices,
 * payments, billing details and identity checks; member — resources only.
 */
enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Billing = 'billing';
    case Member = 'member';

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            self::Admin => [Permission::ViewResources, Permission::ManageResources, Permission::ViewBilling, Permission::ManageBilling,
                Permission::ViewMembers, Permission::ManageMembers, Permission::UpdateOrganization],
            self::Billing => [Permission::ViewResources, Permission::ViewBilling, Permission::ManageBilling, Permission::ManageBillingDetails, Permission::ViewMembers],
            self::Member => [Permission::ViewResources, Permission::ManageResources, Permission::ViewMembers],
        };
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * Roles anyone can be invited to or given; ownership only moves by transfer.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [self::Admin, self::Billing, self::Member];
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
