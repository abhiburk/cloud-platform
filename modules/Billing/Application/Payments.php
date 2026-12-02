<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Http\FilteredPage;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * The organization's payments (top-ups and invoice payments) and its wallet history, read live from CloudBill.
 * Payments are checked against the billing account before they are shown; wallet history is read through the account's
 * own wallet. Amounts are CloudBill's decimal strings, untouched.
 */
final readonly class Payments
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null} newest first, 10 a page */
    public function list(BillingProfile $profile, ?string $cursor = null, ?string $search = null, ?string $status = null, int $limit = FilteredPage::PER_PAGE): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        $page = $this->cloudBill->get('payments', array_filter(['billing_account_id' => $account, 'sort' => '-id', 'limit' => $limit, 'cursor' => $cursor, 'q' => $search, 'status' => $status],
            static fn ($v): bool => $v !== null && $v !== ''));
        $mine = array_values(array_filter(is_array($page['data'] ?? null) ? $page['data'] : [], static fn (mixed $p): bool => is_array($p) && ($p['billing_account_id'] ?? null) === $account));
        $numbers = $this->invoiceNumbers($account, $mine);

        return ['data' => array_map(static fn (array $p): array => self::payment($p, $numbers), $mine), 'next_cursor' => self::cursor($page)];
    }

    /**
     * The Payments page's totals: paid this calendar month (in `$timezone`), the last payment, failures in the last 30
     * days and everything refunded. From the latest 100 of each kind.
     *
     * @return array{currency: string, paid_this_month: array{amount: string, currency: string}, paid_this_month_count: int, last: array<string, mixed>|null, failed_30_days: int, refunded: array{amount: string, currency: string}}
     */
    public function summary(BillingProfile $profile, string $timezone): array
    {
        // shortcut: the latest 100 of each kind; an account paying more often than that a month needs CloudBill to total it.
        $succeeded = $this->list($profile, null, null, 'succeeded', 100)['data'];
        $failed = $this->list($profile, null, null, 'failed', 100)['data'];
        $refunded = $this->list($profile, null, null, 'refunded', 100)['data'];
        $currency = (string) ($succeeded[0]['amount']['currency'] ?? $profile->currency ?? 'INR');
        $monthStart = now($timezone)->startOfMonth();
        $paid = '0.00';
        $count = 0;
        foreach ($succeeded as $p) {
            if (is_string($p['paid_at'] ?? null) && now()->parse($p['paid_at'])->greaterThanOrEqualTo($monthStart)) {
                $paid = bcadd($paid, Commitments::number($p['amount']['amount'] ?? null), 2);
                $count++;
            }
        }
        $since = now()->subDays(30);
        $refundedTotal = '0.00';
        foreach ($refunded as $p) {
            $refundedTotal = bcadd($refundedTotal, Commitments::number($p['refunded']['amount'] ?? null), 2);
        }

        return ['currency' => $currency, 'paid_this_month' => ['amount' => $paid, 'currency' => $currency], 'paid_this_month_count' => $count, 'last' => $succeeded[0] ?? null,
            'failed_30_days' => count(array_filter($failed, static fn (array $p): bool => is_string($p['paid_at'] ?? $p['created_at'] ?? null) ? now()->parse((string) ($p['paid_at'] ?? $p['created_at']))->greaterThan($since) : true)),
            'refunded' => ['amount' => $refundedTotal, 'currency' => $currency]];
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null} newest first, 10 a page */
    public function walletHistory(BillingProfile $profile, ?string $cursor = null, int $limit = FilteredPage::PER_PAGE): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        $page = $this->cloudBill->get("billing-accounts/{$account}/wallet/transactions", array_filter(['limit' => $limit, 'cursor' => $cursor], static fn ($v): bool => $v !== null));
        $rows = array_values(array_filter(is_array($page['data'] ?? null) ? $page['data'] : [], 'is_array'));

        return ['data' => array_map(static fn (array $t): array => [
            'object' => 'wallet_transaction', 'id' => $t['id'], 'type' => $t['type'] ?? null, 'amount' => $t['amount'] ?? null, 'balance_after' => $t['balance_after'] ?? null,
            'description' => $t['reason'] ?? null, 'occurred_at' => $t['occurred_at'] ?? null, 'reverses' => $t['reverses_transaction_id'] ?? null,
        ], $rows), 'next_cursor' => self::cursor($page)];
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<string, string>  $numbers
     * @return array<string, mixed>
     */
    private static function payment(array $p, array $numbers): array
    {
        $money = static fn (mixed $v): array => ['amount' => is_string($v) ? $v : '0.00', 'currency' => (string) $p['currency']];

        return [
            'object' => 'payment', 'id' => $p['id'], 'status' => $p['status'] ?? null, 'purpose' => $p['purpose'] ?? null, 'method' => $p['method'] ?? null,
            'amount' => $money($p['amount'] ?? null), 'refunded' => $money($p['amount_refunded'] ?? null), 'unallocated' => $money($p['amount_unallocated'] ?? null),
            'reference' => $p['provider_reference'] ?? $p['external_reference'] ?? null, 'failure' => $p['failure']['message'] ?? null,
            'paid_at' => $p['succeeded_at'] ?? $p['received_at'] ?? null, 'created_at' => $p['created_at'] ?? null,
            'applied_to' => array_values(array_map(static fn (array $a): array => [
                'kind' => $a['invoice_id'] !== null ? 'invoice' : ($a['wallet_id'] !== null ? 'wallet' : 'debit_note'),
                'invoice_id' => $a['invoice_id'], 'invoice_number' => $a['invoice_id'] === null ? null : ($numbers[$a['invoice_id']] ?? null), 'amount' => $money($a['amount'] ?? null),
            ], array_filter(is_array($p['allocations'] ?? null) ? $p['allocations'] : [], 'is_array'))),
        ];
    }

    /**
     * Numbers of the invoices these payments paid, from the account's latest invoices (one request).
     *
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, string>
     */
    private function invoiceNumbers(string $account, array $payments): array
    {
        $wanted = false;
        foreach ($payments as $p) {
            foreach (is_array($p['allocations'] ?? null) ? $p['allocations'] : [] as $a) {
                $wanted = $wanted || (is_array($a) && ($a['invoice_id'] ?? null) !== null);
            }
        }
        if (! $wanted) {
            return [];
        }
        // shortcut: the latest 100 invoices; an older paid invoice shows without its number (the link still works).
        $numbers = [];
        foreach ($this->cloudBill->get('invoices', ['billing_account_id' => $account, 'sort' => '-id', 'limit' => 100])['data'] ?? [] as $i) {
            if (is_array($i) && ($i['billing_account_id'] ?? null) === $account && is_string($i['number'] ?? null)) {
                $numbers[(string) $i['id']] = $i['number'];
            }
        }

        return $numbers;
    }

    /** @param array<string, mixed> $page */
    private static function cursor(array $page): ?string
    {
        return ($page['meta']['has_more'] ?? false) === true && is_string($page['meta']['next_cursor'] ?? null) ? $page['meta']['next_cursor'] : null;
    }
}
