<?php

declare(strict_types=1);

namespace App\Filament\Support;

/**
 * Links into CloudBill's staff panel (docs/ADMIN_PLAN.md §6). They go through our admin route, which signs the staff
 * member in with a one-time link when CloudBill knows them (CloudBill ADR-0063); otherwise CloudBill asks for a password.
 * Pages under the tenant need its slug (`CLOUDBILL_TENANT_SLUG`); without it every link opens CloudBill's home.
 */
final class CloudBillLinks
{
    public static function home(): string
    {
        return self::open('');
    }

    public static function customer(?string $customerId): string
    {
        return self::open($customerId === null ? '' : "customers/{$customerId}");
    }

    public static function invoice(?string $invoiceId): string
    {
        return self::open($invoiceId === null ? 'invoices' : "invoices/{$invoiceId}");
    }

    /** An offering on CloudBill's Offering prices page (CloudBill ADR-0064), where staff set what it costs. */
    public static function offeringPrices(string $offeringCode): string
    {
        return self::open("offering-prices?tableSearch={$offeringCode}");
    }

    /** The page itself, without signing in (CloudBill asks for a password). */
    public static function direct(string $path): string
    {
        $slug = config('cloudbill.tenant_slug');
        $base = config()->string('cloudbill.admin_url');

        return is_string($slug) ? $base."/{$slug}".($path === '' ? '' : "/{$path}") : $base;
    }

    private static function open(string $path): string
    {
        return route('filament.admin.cloudbill', $path === '' ? [] : ['to' => $path]);
    }
}
