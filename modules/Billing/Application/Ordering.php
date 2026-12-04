<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Validation\ValidationException;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;

/**
 * The billing checks before anything is ordered (machines, volumes, addresses): CloudBill's total for the order (which
 * also proves CloudBill can bill every part of it), and for anything charged upfront from a prepaid wallet, whether
 * the wallet covers it.
 */
final readonly class Ordering
{
    public function __construct(private Prices $prices, private Balance $balance, private Commitments $commitments) {}

    /**
     * CloudBill's total for one period of the order (hourly prices: about a month, 730 h), or a validation error on
     * `billing_cycle` when CloudBill can't price a part of it.
     *
     * @param  list<PriceReference>  $references
     * @return array{amount: string, currency: string}
     */
    public function total(BillingProfile $profile, array $references): array
    {
        try {
            return $this->prices->periodTotal($profile, $references) ?? throw ValidationException::withMessages(['billing_cycle' => 'Prices are not available right now. Try again in a minute.']);
        } catch (CloudBillException $exception) {
            if ($exception->isValidation()) {
                throw ValidationException::withMessages(['billing_cycle' => 'This combination can\'t be billed for your account. Choose another option.']);
            }
            throw $exception;
        }
    }

    /**
     * Refuses an order CloudBill can't price, and an upfront one a prepaid wallet doesn't cover.
     *
     * @param  list<PriceReference>  $references
     * @param  string|null  $upfront  the period charged upfront ("month", "year"), or null for hourly
     */
    public function check(BillingProfile $profile, array $references, ?string $upfront): void
    {
        $total = $this->total($profile, $references);
        if ($upfront !== null && $profile->payment_model === 'prepaid' && ! $this->covers($profile, $total)) {
            throw ValidationException::withMessages(['billing_cycle' => "This is charged upfront: {$total['currency']} {$total['amount']} plus tax for the first {$upfront}. Add funds to your wallet, or choose hourly billing."]);
        }
    }

    /**
     * "Yearly, paid monthly": the yearly prices CloudBill has a commitment for are collected monthly, so what is charged
     * now is their first instalment plus any other part's own period. Refused when the item ordered (the first
     * reference) can't be paid monthly, or a prepaid wallet doesn't cover that first charge.
     *
     * @param  list<PriceReference>  $references
     * @return array{first: array{amount: string, currency: string}, total: array{amount: string, currency: string}, count: int, now: array{amount: string, currency: string}}
     */
    public function checkPaidMonthly(BillingProfile $profile, array $references): array
    {
        $quote = $this->paidMonthly($profile, $references);
        if ($profile->payment_model === 'prepaid' && ! $this->covers($profile, $quote['now'])) {
            throw ValidationException::withMessages(['billing_cycle' => "The first monthly instalment is charged now: {$quote['now']['currency']} {$quote['now']['amount']} plus tax. Add funds to your wallet, or choose hourly billing."]);
        }

        return $quote;
    }

    /**
     * CloudBill's instalments for paying these prices monthly over their term, and what is charged now (`now`: the first
     * instalments plus a month of any part only priced monthly).
     *
     * @param  list<PriceReference>  $references
     * @return array{first: array{amount: string, currency: string}, total: array{amount: string, currency: string}, count: int, now: array{amount: string, currency: string}}
     */
    public function paidMonthly(BillingProfile $profile, array $references): array
    {
        // The first reference is what is ordered (the machine, volume or network): CloudBill must offer it paid monthly.
        $main = $references[0] ?? null;
        if ($main === null || $main->billingCycle === null || $this->commitments->definitionFor($main->offering, $main->billingCycle) === null) {
            throw ValidationException::withMessages(['paid_monthly' => 'This can\'t be paid monthly. Choose another billing option.']);
        }
        // Parts with a commitment are paid monthly; any other part is charged for its own period now (a month, or a year).
        $committed = array_values(array_filter($references, fn (PriceReference $r): bool => $r->billingCycle !== null && $this->commitments->definitionFor($r->offering, $r->billingCycle) !== null));
        $others = array_values(array_filter($references, fn (PriceReference $r): bool => ! in_array($r, $committed, true)));
        try {
            $quote = $this->commitments->quote((string) $profile->cloudbill_billing_account_id, $committed);
        } catch (CloudBillException $exception) {
            if (! $exception->isValidation()) {
                throw $exception;
            }
            $quote = null;
        }
        if ($quote === null) {
            throw ValidationException::withMessages(['paid_monthly' => 'This can\'t be paid monthly for your account. Choose another billing option.']);
        }
        $now = $others === [] ? $quote['first'] : ['amount' => bcadd(Commitments::number($quote['first']['amount']), Commitments::number($this->total($profile, $others)['amount']), 2), 'currency' => $quote['first']['currency']];

        return [...$quote, 'now' => $now];
    }

    /**
     * Whether the wallet's available funds cover a pre-tax total (tax is added when charged).
     *
     * shortcut: compares against the pre-tax total, so a wallet covering only that may end slightly short once tax is charged;
     * CloudBill retries what it couldn't charge and collections follow. Upgrade with a tax-inclusive quote from CloudBill.
     *
     * @param  array{amount: string, currency: string}  $total
     */
    public function covers(BillingProfile $profile, array $total): bool
    {
        $available = $this->balance->of($profile)['wallet']['available']['amount'] ?? '0.00';

        return is_string($available) && is_numeric($available) && is_numeric($total['amount']) && bccomp($available, $total['amount'], 4) >= 0;
    }

    /**
     * The price, when CloudBill quotes it for this account; otherwise "<what> is not offered <cycle>" on `$field`
     * (staff haven't priced that billing option in CloudBill).
     *
     * @throws ValidationException
     */
    public function offered(BillingProfile $profile, ?PriceReference $price, string $field, string $message): PriceReference
    {
        return ($price === null ? null : $this->first($profile, [$price])) ?? throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * The first of several prices CloudBill can quote for this account (an option's candidates, best first).
     *
     * @param  list<PriceReference>  $candidates
     */
    public function first(BillingProfile $profile, array $candidates): ?PriceReference
    {
        foreach ($candidates as $candidate) {
            if ($this->prices->quote($profile, ['candidate' => $candidate]) !== []) {
                return $candidate;
            }
        }

        return null;
    }
}
