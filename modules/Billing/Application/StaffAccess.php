<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Throwable;

/**
 * Our staff and CloudBill's panel (CloudBill ADR-0063; docs/ADMIN_PLAN.md §6): a one-time sign-in link for a staff
 * member, and the tenant's billing at a glance for the admin dashboard.
 */
final readonly class StaffAccess
{
    public function __construct(private CloudBillClient $cloudBill, private Cache $cache) {}

    /**
     * A one-time link that signs `$email` into CloudBill on `$path` (relative to the tenant's panel), or null when
     * CloudBill has no such staff member, the key may not ask, or CloudBill cannot be reached (the caller then opens the
     * plain page and CloudBill asks for a password as usual).
     */
    public function signInLink(string $email, ?string $path): ?string
    {
        try {
            $url = $this->cloudBill->post('staff-sign-in-links', array_filter(['email' => $email, 'path' => $path], static fn (?string $v): bool => $v !== null && $v !== ''))['data']['url'] ?? null;

            return is_string($url) && str_starts_with($url, 'http') ? $url : null;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Collected this month, receivables and overdue for one currency, as CloudBill reports them (cached five minutes).
     *
     * @return array{collected: string, receivables: string, overdue: string, overdue_invoices: int}|null null when CloudBill cannot answer
     */
    public function summary(string $currency): ?array
    {
        try {
            /** @var array<string, mixed> $data */
            $data = $this->cache->remember("billing.summary.{$currency}", 300, fn (): array => $this->cloudBill->get('reports/billing-summary',
                ['timezone' => config()->string('app.timezone'), 'currency' => $currency])['data'] ?? []);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
        foreach (is_array($data['currencies'] ?? null) ? $data['currencies'] : [] as $row) {
            if (is_array($row) && ($row['currency'] ?? null) === $currency) {
                return ['collected' => (string) ($row['collected_this_month']['amount'] ?? '0'), 'receivables' => (string) ($row['receivables']['amount'] ?? '0'),
                    'overdue' => (string) ($row['overdue']['amount'] ?? '0'), 'overdue_invoices' => (int) ($row['overdue_invoices'] ?? 0)];
            }
        }

        return ['collected' => '0', 'receivables' => '0', 'overdue' => '0', 'overdue_invoices' => 0];
    }
}
