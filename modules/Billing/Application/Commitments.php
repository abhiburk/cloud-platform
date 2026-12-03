<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Catalog\Domain\BillingCycle;

/**
 * "Yearly, paid monthly": a resource billed at its yearly price, collected in monthly instalments (CloudBill fixed-term
 * commitments, ADR-0059 there). Staff configure it in CloudBill: it is offered for a yearly offering when CloudBill has
 * an active commitment definition for it (one year, the annual price, collected in instalments), and that definition's
 * rules apply (what a downgrade does, what leaving early costs). The portal keeps no billing rules of its own.
 */
final readonly class Commitments
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** Whether any long-term offering can be paid monthly. */
    public function offered(): bool
    {
        return $this->definitions() !== [];
    }

    /** The commitment definition for paying an offering's price of this cycle monthly, or null where CloudBill has none. */
    public function definitionFor(string $offering, string $cycle = BillingCycle::ANNUAL): ?string
    {
        return $this->definitions()["{$offering}|{$cycle}"]['code'] ?? null;
    }

    /**
     * What a customer is told before paying an offering monthly (null where it can't be).
     *
     * @return array{downgrade: string, early_termination: string, early_termination_percent: string|null}|null
     */
    public function rulesFor(?string $offering, string $cycle = BillingCycle::ANNUAL): ?array
    {
        $d = $offering === null ? null : ($this->definitions()["{$offering}|{$cycle}"] ?? null);

        return $d === null ? null : ['downgrade' => $d['downgrade'], 'early_termination' => $d['early_termination'],
            'early_termination_percent' => $d['early_termination_percent'] === null ? null : rtrim(rtrim(bcmul(self::number($d['early_termination_percent']), '100', 4), '0'), '.')];
    }

    /**
     * The rules of paying each long term of an offering monthly, by cycle (null when none can be).
     *
     * @return array<string, array{downgrade: string, early_termination: string, early_termination_percent: string|null}>|null
     */
    public function rulesByCycle(?string $offering): ?array
    {
        $rules = [];
        foreach (BillingCycle::cases() as $cycle) {
            if ($cycle->payableMonthly() && ($r = $this->rulesFor($offering, $cycle->value)) !== null) {
                $rules[$cycle->value] = $r;
            }
        }

        return $rules === [] ? null : $rules;
    }

    /**
     * The commitment a resource's price is registered under: a yearly price paid monthly, where CloudBill offers it.
     *
     * @param  array<string, mixed>|null  $reference  a stored price reference
     */
    public function forReference(bool $paidMonthly, ?array $reference): ?string
    {
        $cycle = $reference === null ? null : BillingCycle::tryFrom(is_string($reference['billing_cycle'] ?? null) ? $reference['billing_cycle'] : null);

        return $paidMonthly && $cycle?->payableMonthly() === true ? $this->definitionFor((string) $reference['offering'], $cycle->value) : null;
    }

    /** Paying monthly applies to terms longer than a month (yearly, 6 months, 3 years…). */
    public static function paidMonthly(BillingCycle $cycle, bool $asked): bool
    {
        if ($asked && ! $cycle->payableMonthly()) {
            throw ValidationException::withMessages(['paid_monthly' => 'Only a term longer than a month (such as yearly) can be paid monthly.']);
        }

        return $asked;
    }

    /**
     * Instalments of committing these yearly prices now, from CloudBill's quote: the first one (charged now), the total
     * for the year and how many. Prices CloudBill has no commitment for are left out.
     *
     * @param  list<PriceReference>  $references  yearly prices
     * @return array{first: array{amount: string, currency: string}, total: array{amount: string, currency: string}, count: int}|null
     */
    public function quote(string $billingAccountId, array $references): ?array
    {
        $items = [];
        foreach ($references as $r) {
            if ($r->billingCycle !== null && ($code = $this->definitionFor($r->offering, $r->billingCycle)) !== null) {
                $items[] = [...$r->quoteItem('1'), 'commitment' => $code];
            }
        }
        if ($items === []) {
            return null;
        }
        $commitments = $this->cloudBill->post('pricing/quotes', ['billing_account_id' => $billingAccountId, 'items' => $items])['data']['commitments'] ?? [];
        $first = $total = null;
        $count = 0;
        foreach (is_array($commitments) ? $commitments : [] as $c) {
            $installments = $c['collection']['installments'] ?? [];
            if (! is_array($c) || ! is_array($installments) || $installments === []) {
                continue;
            }
            $currency = (string) $c['total']['currency'];
            $first = ['amount' => bcadd(self::number($first['amount'] ?? null), self::number($installments[0]['amount']['amount'] ?? null), 2), 'currency' => $currency];
            $total = ['amount' => bcadd(self::number($total['amount'] ?? null), self::number($c['total']['amount'] ?? null), 2), 'currency' => $currency];
            $count = max($count, count($installments));
        }

        return $first === null || $total === null ? null : ['first' => $first, 'total' => $total, 'count' => $count];
    }

    /** @return numeric-string */
    public static function number(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : '0';
    }

    /**
     * CloudBill's active fixed-term commitments collected in instalments, by offering and cycle: a term as long as the
     * cycle (a year on the annual price, 3 years on a 3-year price…). Cached ten minutes; staff changes appear within that.
     *
     * @return array<string, array{code: string, downgrade: string, early_termination: string, early_termination_percent: string|null}>
     */
    private function definitions(): array
    {
        /** @var array<string, array{code: string, downgrade: string, early_termination: string, early_termination_percent: string|null}> */
        return Cache::remember('commitments.definitions', 600, function (): array {
            $found = [];
            foreach ($this->cloudBill->get('pricing/commitment-definitions')['data'] ?? [] as $d) {
                if (! is_array($d) || ($d['status'] ?? null) !== 'active' || ($d['commitment_type'] ?? null) !== 'fixed_term' || ! is_string($d['offering'] ?? null)
                    || ($d['collection']['mode'] ?? null) !== 'installments' || ! is_string($d['entitlement_cycle'] ?? null)) {
                    continue;
                }
                $cycle = BillingCycle::tryFrom($d['entitlement_cycle']);
                $count = (int) ($d['term']['count'] ?? 0);
                $termMonths = match ($d['term']['unit'] ?? null) {
                    'year' => 12 * $count, 'month' => $count, default => null
                };
                $key = "{$d['offering']}|{$d['entitlement_cycle']}";
                if ($cycle === null || ! $cycle->payableMonthly() || $termMonths !== $cycle->months() || isset($found[$key])) {
                    continue;
                }
                $found[$key] = ['code' => (string) $d['code'], 'downgrade' => (string) ($d['downgrade'] ?? 'keep_commitment'),
                    'early_termination' => (string) ($d['early_termination'] ?? 'none'),
                    'early_termination_percent' => is_string($d['early_termination_percent'] ?? null) ? $d['early_termination_percent'] : null];
            }

            return $found;
        });
    }
}
