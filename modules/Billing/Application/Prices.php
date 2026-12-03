<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\Cache;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Throwable;

/**
 * Prices as CloudBill quotes them for one billing account (its price book, currency and discounts). The platform never
 * adds, multiplies or converts prices: an hourly price's monthly estimate is CloudBill's quote for 730 hours.
 * Quotes are cached per account for 10 minutes; prices change by new versions with future effective dates.
 */
final readonly class Prices
{
    /** Hours in an average month (365 × 24 / 12), the basis of every "per month" estimate. */
    public const string HOURS_PER_MONTH = '730';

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
        $byReference = Cache::remember('prices.'.$account.'.'.hash('sha256', implode("\n", array_keys($unique))), 600, function () use ($account, $unique): array {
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
     * Active prices in the default price book, for staff to choose what a catalog item is sold at.
     *
     * @return array<string, array{label: string, reference: PriceReference}> option value → label and reference
     */
    public function options(): array
    {
        $book = null;
        foreach ($this->cloudBill->get('pricing/price-books', ['per_page' => 100])['data'] ?? [] as $candidate) {
            if (is_array($candidate) && ($candidate['is_default'] ?? false) === true) {
                $book = (string) $candidate['code'];
            }
        }
        if ($book === null) {
            return [];
        }
        $units = [];
        $options = [];
        foreach ($this->cloudBill->get("pricing/price-books/{$book}/prices", ['per_page' => 100])['data'] ?? [] as $price) {
            if (! is_array($price) || ($price['status'] ?? null) !== 'active' || ! is_string($price['offering'] ?? null)) {
                continue;
            }
            $charge = (string) ($price['charge_type'] ?? 'recurring');
            $meter = is_string($price['meter'] ?? null) ? $price['meter'] : null;
            $cycles = $charge === 'usage' ? [null] : (is_array($price['billing_cycles'] ?? null) && $price['billing_cycles'] !== [] ? $price['billing_cycles'] : [null]);
            foreach ($cycles as $cycle) {
                $cycle = is_string($cycle) ? $cycle : (is_array($cycle) && is_string($cycle['code'] ?? null) ? $cycle['code'] : null);
                $unit = $meter !== null ? ($units[$meter] ??= $this->meterUnit($meter)) : match ($cycle) {
                    'hourly' => 'hour', 'daily' => 'day', 'monthly' => 'month', 'annual' => 'year', default => $charge === 'one_time' ? 'once' : (string) $cycle
                };
                $reference = new PriceReference($price['offering'], $charge, $meter, $cycle, $unit);
                $rates = array_map(static fn (array $r): string => ($r['currency'] ?? '').' '.($r['unit_amount'] ?? $r['flat_amount'] ?? '?'),
                    array_values(array_filter(is_array($price['rates'] ?? null) ? $price['rates'] : [], static fn (mixed $r): bool => is_array($r) && (($r['billing_cycle'] ?? null) === $cycle || $cycle === null))));
                $options[$reference->key()] = [
                    'label' => "{$price['offering']} · per {$unit} · ".implode(', ', array_unique($rates)).' ('.($price['code'] ?? '').')',
                    'reference' => $reference,
                ];
            }
        }
        ksort($options);

        return $options;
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

    private function meterUnit(string $meter): string
    {
        try {
            $unit = $this->cloudBill->get("catalog/meters/{$meter}")['data']['unit'] ?? null;
        } catch (Throwable) {
            $unit = null;
        }

        return is_string($unit) && $unit !== '' ? $unit : 'unit';
    }

    /** "0.0110" → "0.011", "2.5000" → "2.50": at least two decimals, no trailing zeros beyond them. */
    private static function trimmed(string $decimal): string
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return $whole.'.'.str_pad(rtrim($fraction, '0'), 2, '0');
    }
}
