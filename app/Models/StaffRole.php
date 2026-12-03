<?php

declare(strict_types=1);

namespace App\Models;

/**
 * What a staff member works on (docs/ADMIN_PLAN.md §7.3): the admin's menu groups each role sees. Admins see all,
 * including the team and the audit log.
 */
enum StaffRole: string
{
    case Admin = 'admin';
    case Operations = 'operations';
    case Support = 'support';
    case Finance = 'finance';

    /** Menu groups (navigation groups) per role; the dashboard is everyone's. */
    private const array AREAS = [
        'operations' => ['Customers', 'Orders', 'Support', 'Products', 'Services & pricing', 'Infrastructure'],
        'support' => ['Customers', 'Support', 'Orders'],
        'finance' => ['Customers', 'Billing', 'Services & pricing'],
    ];

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Operations => 'Operations',
            self::Support => 'Support',
            self::Finance => 'Finance',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Everything, including the team, settings and the audit log.',
            self::Operations => 'Customers, orders, support, products, pricing and infrastructure.',
            self::Support => 'Customers, support tickets and orders.',
            self::Finance => 'Customers, billing and pricing.',
        };
    }

    /** Whether this role sees a menu group (null: pages outside the groups, such as the dashboard). */
    public function sees(?string $group): bool
    {
        return $this === self::Admin || $group === null || in_array($group, self::AREAS[$this->value], true);
    }
}
