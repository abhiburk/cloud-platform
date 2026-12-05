<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;

/**
 * Prices as CloudBill quotes them for one billing account (its price book, currency and discounts). The platform never
 * adds, multiplies or converts prices: an hourly price's monthly estimate is CloudBill's quote for 730 hours.
 * Quotes are cached per account for a minute (CACHE_SECONDS).
 */
final readonly class Prices
{
    /** Hours in an average month (365 × 24 / 12), the basis of every "per month" estimate. */
    public const string HOURS_PER_MONTH = '730';

    /** How long a quote is reused for an account. */
    public const int CACHE_SECONDS = 60;

    /** CloudBill events that drop the cached prices (the webhook endpoint subscribes to them too). */
    public const array EVENTS = ['price.activated', 'price.archived', 'price_book.assignment_changed'];

    /**
     * CloudBill changed a price or a customer's book (its price.* / price_book.assignment_changed webhooks): drop
     * every cached quote (keyed under a generation), what is offered, and the customer's book.
     */
    public static function forget(?string $cloudBillCustomerId = null): void
    {
        Cache::increment('prices.generation');
        Cache::forget('prices.priced-offerings');
        Cache::forget('prices.priced-books');
        if ($cloudBillCustomerId !== null) {
            Cache::forget("prices.book.{$cloudBillCustomerId}");
        }
    }

    public function __construct(private CloudBillClient $cloudBill) {}

    /**
     * @param  array<string, PriceReference>  $references  your key → price reference
     * @return array<string, array{unit: string, amount: array{amount: string, currency: string}, monthly: array{amount: string, currency: string}|null}> priced keys only
     */
    public function quote(BillingProfile $profile, array $references): array
    {
        if ($references === [] || ! $profile->isSetUp()) {
            return [];
        }
        $unique = [];
        foreach ($references as $reference) {
            $unique[$reference->key()] = $reference;
        }
        ksort($unique);
        $account = (string) $profile->cloudbill_billing_account_id;

        /** @var array<string, array{unit: string, amount: array{amount: string, currency: string}, monthly: array{amount: string, currency: string}|null}> $byReference */
        // A minute: a price staff change in CloudBill shows here within a minute (CloudBill announces no price changes).
        $byReference = Cache::remember('prices.'.Cache::get('prices.generation', 0).'.'.$account.'.'.hash('sha256', implode("\n", array_keys($unique))), self::CACHE_SECONDS, function () use ($account, $unique): array {
            try {
                return $this->quoteAll($account, $unique);
            } catch (CloudBillException $exception) {
                if (! $exception->isValidation()) {
                    throw $exception;
                }
                // One price CloudBill can't quote (archived, no rate in this currency) must not hide the others.
                $priced = [];
                foreach ($unique as $key => $reference) {
                    try {
                        $priced += $this->quoteAll($account, [$key => $reference]);
                    } catch (CloudBillException $one) {
                        report($one);
                    }
                }

                return $priced;
            }
        });

        $result = [];
        foreach ($references as $key => $reference) {
            if (isset($byReference[$reference->key()])) {
                $result[$key] = $byReference[$reference->key()];
            }
        }

        return $result;
    }

    /**
     * CloudBill's total for a set of items over one period (hourly prices × 730 hours, i.e. about a month; recurring
     * ones × 1 of their cycle), for the summary and the wallet check before something is ordered. The platform never
     * sums prices itself. A price CloudBill can't quote makes the whole call fail (validation): the order is refused.
     *
     * @param  list<PriceReference>  $references
     * @return array{amount: string, currency: string}|null
     */
    public function periodTotal(BillingProfile $profile, array $references): ?array
    {
        if ($references === [] || ! $profile->isSetUp()) {
            return null;
        }
        $items = array_map(static fn (PriceReference $r): array => $r->quoteItem($r->unit === 'hour' ? self::HOURS_PER_MONTH : '1'), $references);
        $total = $this->cloudBill->post('pricing/quotes', ['billing_account_id' => $profile->cloudbill_billing_account_id, 'items' => $items])['data']['totals']['total'] ?? null;

        return is_array($total) && is_string($total['amount'] ?? null) ? ['amount' => $total['amount'], 'currency' => (string) $total['currency']] : null;
    }

    /**
     * The same period as periodTotal, line by line (before tax): what each reference costs for its period (an hourly
     * one for a month), for a coupon check.
     *
     * @param  list<PriceReference>  $references
     * @return list<array{offering: string, charge_type: string, amount: string, currency: string}>
     */
    public function periodLines(BillingProfile $profile, array $references): array
    {
        if ($references === [] || ! $profile->isSetUp()) {
            return [];
        }
        $items = array_map(static fn (PriceReference $r): array => $r->quoteItem($r->unit === 'hour' ? self::HOURS_PER_MONTH : '1'), $references);
        $lines = $this->cloudBill->post('pricing/quotes', ['billing_account_id' => $profile->cloudbill_billing_account_id, 'items' => $items])['data']['lines'] ?? [];
        $out = [];
        foreach ($references as $i => $reference) {
            $total = $lines[$i]['total'] ?? null;
            if (is_array($total) && is_string($total['amount'] ?? null)) {
                $out[] = ['offering' => $reference->offering, 'charge_type' => $reference->chargeType, 'amount' => $total['amount'], 'currency' => (string) $total['currency']];
            }
        }

        return $out;
    }

    /**
     * What each offering is priced on now, in any active price book (CloudBill ADR-0064; a customer's own book may price
     * what the default one doesn't, and only that customer can buy it): offering code → its billing options ("Hourly",
     * "By usage", "Monthly", "Yearly", "One-time"…). Cached a minute.
     *
     * @return array<string, list<string>>
     */
    public function pricedOfferings(): array
    {
        return $this->pricedIndex()['options'];
    }

    /**
     * The price books each offering is priced in: offering code → book names, the default book as "Default", first.
     *
     * @return array<string, list<string>>
     */
    public function pricedBooks(): array
    {
        return $this->pricedIndex()['books'];
    }

    /**
     * The price book an organization is priced from (CloudBill ADR-0065: one per customer, no other book is tried):
     * its name, whether it is the tenant's default, and whether it was assigned or is the default for want of one.
     * Cached a minute; null when CloudBill can't say.
     *
     * @return array{name: string, code: string, is_default: bool, source: string}|null
     */
    public function bookOf(BillingProfile $profile): ?array
    {
        if (! $this->cloudBill->isConfigured() || $profile->cloudbill_customer_id === null) {
            return null;
        }

        return Cache::remember("prices.book.{$profile->cloudbill_customer_id}", self::CACHE_SECONDS, function () use ($profile): ?array {
            $data = $this->cloudBill->get("pricing/customers/{$profile->cloudbill_customer_id}/price-book")['data'] ?? null;
            $book = is_array($data) && is_array($data['price_book'] ?? null) ? $data['price_book'] : null;

            return $book === null ? null : ['name' => (string) ($book['name'] ?? $book['code'] ?? ''), 'code' => (string) ($book['code'] ?? ''),
                'is_default' => ($book['is_default'] ?? false) === true, 'source' => (string) ($data['source'] ?? '')];
        });
    }

    /** @return array{options: array<string, list<string>>, books: array<string, list<string>>} */
    private function pricedIndex(): array
    {
        /** @var mixed $options */
        $options = Cache::get('prices.priced-offerings');
        /** @var mixed $books */
        $books = Cache::get('prices.priced-books');
        if (! $this->cloudBill->isConfigured() || (is_array($options) && is_array($books))) {
            /** @var array<string, list<string>> $options */
            $options = is_array($options) ? $options : [];
            /** @var array<string, list<string>> $books */
            $books = is_array($books) ? $books : [];

            return ['options' => $options, 'books' => $books];
        }
        $options = [];
        $books = [];
        foreach ($this->cloudBill->get('pricing/price-books', ['limit' => 200])['data'] ?? [] as $book) {
            if (! is_array($book) || ($book['status'] ?? 'active') !== 'active' || ! is_string($book['code'] ?? null)) {
                continue;
            }
            $label = ($book['is_default'] ?? false) === true ? 'Default' : (string) ($book['name'] ?? $book['code']);
            $cursor = null;
            do {
                $page = $this->cloudBill->get("pricing/price-books/{$book['code']}/prices", array_filter(['limit' => 200, 'filter' => ['status' => 'active'], 'cursor' => $cursor]));
                foreach ($page['data'] ?? [] as $price) {
                    $from = is_array($price) ? ($price['effective_from'] ?? null) : null;
                    $to = is_array($price) ? ($price['effective_to'] ?? null) : null;
                    if (! is_array($price) || ($price['status'] ?? 'active') !== 'active' || ! is_string($price['offering'] ?? null) || (is_string($from) && $from > now()->toIso8601ZuluString()) || (is_string($to) && $to <= now()->toIso8601ZuluString())) {
                        continue;
                    }
                    $meter = is_string($price['meter'] ?? null) ? $price['meter'] : '';
                    $found = match ($price['charge_type'] ?? null) {
                        'usage' => [str_ends_with($meter, '.hours') ? 'Hourly' : 'By usage'],
                        'one_time' => ['One-time'],
                        default => array_map(static fn (mixed $c): string => BillingCycle::tryFrom((string) $c)?->label() ?? (string) $c, is_array($price['billing_cycles'] ?? null) ? $price['billing_cycles'] : []),
                    };
                    $options[$price['offering']] = array_values(array_unique([...($options[$price['offering']] ?? []), ...$found]));
                    $books[$price['offering']] = array_values(array_unique([...($books[$price['offering']] ?? []), $label]));
                }
                $cursor = ($page['meta']['has_more'] ?? false) === true && is_string($page['meta']['next_cursor'] ?? null) ? $page['meta']['next_cursor'] : null;
            } while ($cursor !== null);
        }
        $order = ['Hourly' => 0, 'By usage' => 0, 'Monthly' => 1, 'Yearly' => 3, 'One-time' => 9];
        foreach ($options as &$list) {
            usort($list, static fn (string $a, string $b): int => [$order[$a] ?? 2, $a] <=> [$order[$b] ?? 2, $b]);
        }
        unset($list);
        foreach ($books as &$names) {
            usort($names, static fn (string $a, string $b): int => [$a !== 'Default', $a] <=> [$b !== 'Default', $b]);
        }
        unset($names);
        Cache::put('prices.priced-offerings', $options, self::CACHE_SECONDS);
        Cache::put('prices.priced-books', $books, self::CACHE_SECONDS);

        return ['options' => $options, 'books' => $books];
    }

    /**
     * @param  array<string, PriceReference>  $references
     * @return array<string, array{unit: string, amount: array{amount: string, currency: string}, monthly: array{amount: string, currency: string}|null}>
     */
    private function quoteAll(string $account, array $references): array
    {
        $items = [];
        foreach ($references as $reference) {
            $items[] = $reference->quoteItem('1');
            if ($reference->unit === 'hour') {
                $items[] = $reference->quoteItem(self::HOURS_PER_MONTH);
            }
        }
        $lines = $this->cloudBill->post('pricing/quotes', ['billing_account_id' => $account, 'items' => $items])['data']['lines'] ?? [];

        $priced = [];
        $i = 0;
        foreach ($references as $key => $reference) {
            $line = $lines[$i++] ?? [];
            $one = $line['total'] ?? null;
            $month = $reference->unit === 'hour' ? ($lines[$i++]['total'] ?? null) : ($reference->unit === 'month' ? $one : null);
            if (is_array($one) && is_string($one['amount'] ?? null)) {
                // A rate below the currency's smallest unit (₹0.011 per GB-hour) is shown as it is: the line's exact amount
                // (after the customer's pricing rules), not its total rounded to paise.
                $exact = is_string($line['amount'] ?? null) && is_numeric($line['amount']) && $reference->unit !== 'month' ? self::trimmed($line['amount']) : $one['amount'];
                $priced[$key] = ['unit' => $reference->unit, 'amount' => ['amount' => $exact, 'currency' => (string) $one['currency']],
                    'monthly' => is_array($month) && is_string($month['amount'] ?? null) ? ['amount' => $month['amount'], 'currency' => (string) $month['currency']] : null];
            }
        }

        return $priced;
    }

    /** "0.0110" → "0.011", "2.5000" → "2.50": at least two decimals, no trailing zeros beyond them. */
    private static function trimmed(string $decimal): string
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return $whole.'.'.str_pad(rtrim($fraction, '0'), 2, '0');
    }
}
