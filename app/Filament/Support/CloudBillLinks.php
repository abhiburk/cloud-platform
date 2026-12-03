<?php

declare(strict_types=1);

namespace App\Filament\Support;

/**
 * Links into CloudBill's staff panel (docs/ADMIN_PLAN.md §6). Without a tenant slug configured they open CloudBill's
 * home; the one-time sign-in hand-off comes with A3.
 */
final class CloudBillLinks
{
    public static function home(): string
    {
        $slug = config('cloudbill.tenant_slug');

        return config()->string('cloudbill.admin_url').(is_string($slug) ? "/{$slug}" : '');
    }

    /** CloudBill's page for a customer, when we know both the tenant and the customer. */
    public static function customer(?string $customerId): string
    {
        return is_string(config('cloudbill.tenant_slug')) && $customerId !== null ? self::home()."/customers/{$customerId}" : self::home();
    }
}
