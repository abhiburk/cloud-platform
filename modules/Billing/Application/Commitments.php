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

    /** Whether any yearly offering can be paid monthly. */
    public function offered(): bool
    {
        return $this->definitions() !== [];
    }

    /** The commitment definition for paying a yearly offering monthly, or null where CloudBill has none. */
    public function definitionFor(string $offering): ?string
    {
        return $this->definitions()[$offering]['code'] ?? null;
    }

    /**
     * What a customer is told before paying an offering monthly (null where it can't be).
     *
     * @return array{downgrade: string, early_termination: string, early_termination_percent: string|null}|null
     */
    public function rulesFor(?string $offering): ?array
    {
        $d = $offering === null ? null : ($this->definitions()[$offering] ?? null);

        return $d === null ? null : ['downgrade' => $d['downgrade'], 'early_termination' => $d['early_termination'],
            'early_termination_percent' => $d['early_termination_percent'] === null ? null : rtrim(rtrim(bcmul(self::number($d['early_termination_percent']), '100', 4), '0'), '.')];
    }

    /**
     * The commitment a resource's price is registered under: a yearly price paid monthly, where CloudBill offers it.
     *
     * @param  array<string, mixed>|null  $reference  a stored price reference
     */
    public function forReference(bool $paidMonthly, ?array $reference): ?string
    {
        return $paidMonthly && $reference !== null && ($reference['billing_cycle'] ?? null) === 'annual' ? $this->definitionFor((string) $reference['offering']) : null;
    }

    /** "Yearly, paid monthly" applies to yearly billing only. */
    public static function paidMonthly(BillingCycle $cycle, bool $asked): bool
    {
        if ($asked && $cycle !== BillingCycle::Annual) {
            throw ValidationException::withMessages(['paid_monthly' => 'Only yearly billing can be paid monthly.']);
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
            if (($code = $this->definitionFor($r->offering)) !== null) {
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
     * CloudBill's active one-year commitments on an annual price collected in instalments, by offering (cached for ten
     * minutes; staff changes appear within that).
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
                    || ($d['entitlement_cycle'] ?? null) !== 'annual' || ($d['collection']['mode'] ?? null) !== 'installments'
                    || ($d['term']['unit'] ?? null) !== 'year' || (int) ($d['term']['count'] ?? 0) !== 1 || isset($found[$d['offering']])) {
                    continue;
                }
                $found[$d['offering']] = ['code' => (string) $d['code'], 'downgrade' => (string) ($d['downgrade'] ?? 'keep_commitment'),
                    'early_termination' => (string) ($d['early_termination'] ?? 'none'),
                    'early_termination_percent' => is_string($d['early_termination_percent'] ?? null) ? $d['early_termination_percent'] : null];
            }

            return $found;
        });
    }
}
