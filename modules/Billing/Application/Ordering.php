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
    public function __construct(private Prices $prices, private Balance $balance) {}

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
