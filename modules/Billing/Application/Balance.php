<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * What the customer can spend, as CloudBill reports it (credit status and wallet): the wallet's available balance for
 * prepaid, credit used and left for pay later. Read live, never computed or cached here. The level only compares
 * CloudBill's figures with CloudBill's own thresholds (bcmath, no floats):
 * - prepaid: critical at or below the balance needed to stay ready; low below the wallet's low-balance threshold
 *   (or twice that minimum when none is set);
 * - pay later: critical over the limit; low with under a fifth of the limit left.
 */
final readonly class Balance
{
    public function __construct(private CloudBillClient $cloudBill, private Funding $funding, private TrialCredits $trials) {}

    /** @return array<string, mixed> */
    public function of(BillingProfile $profile): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        $credit = $this->cloudBill->get("billing-accounts/{$account}/credit")['data'] ?? [];
        $currency = (string) ($credit['currency'] ?? $profile->currency);
        $model = (string) ($credit['payment_model'] ?? $profile->payment_model);
        // A trial's credit left (CloudBill ADR-0060): charges use it first, so it counts toward what can be spent.
        $trial = $this->trials->left($profile);
        $trial = $trial !== null && bccomp($trial['amount'], '0', 2) > 0 ? $trial : null;

        if ($model === 'postpaid') {
            $limit = self::amount($credit['credit_limit']['amount'] ?? null);
            $left = self::amount($credit['available_credit']['amount'] ?? null);
            $level = match (true) {
                ($credit['over_limit'] ?? false) === true => 'critical',
                $limit !== null && $left !== null && bccomp(bcmul($left, '5', 4), $limit, 4) < 0 => 'low',
                default => 'ok',
            };

            return ['object' => 'billing_balance', 'payment_model' => 'postpaid', 'currency' => $currency, 'level' => $level, 'wallet' => null, 'trial' => $trial,
                'credit' => ['limit' => $credit['credit_limit'] ?? null, 'used' => $credit['exposure']['total'] ?? null, 'available' => $credit['available_credit'] ?? null, 'over_limit' => ($credit['over_limit'] ?? false) === true]];
        }

        $wallet = $this->cloudBill->get("billing-accounts/{$account}/wallet")['data'] ?? [];
        $available = bcadd(self::amount($credit['wallet']['available']['amount'] ?? null) ?? '0.00', $trial['amount'] ?? '0', 2);
        $minimum = $this->funding->readyMinimum($currency);
        $threshold = self::amount($wallet['low_balance_threshold']['amount'] ?? null) ?? ($minimum === null ? null : bcmul($minimum, '2', 2));
        $level = match (true) {
            // Trial credit left keeps the account ready, whatever the minimum (CloudBill ADR-0060).
            $trial === null && bccomp($available, $minimum ?? '0', 4) <= 0 => 'critical',
            $threshold !== null && bccomp($available, $threshold, 4) < 0 => 'low',
            default => 'ok',
        };

        return ['object' => 'billing_balance', 'payment_model' => 'prepaid', 'currency' => $currency, 'level' => $level, 'credit' => null, 'trial' => $trial,
            'wallet' => ['available' => $credit['wallet']['available'] ?? null, 'cash' => $credit['wallet']['cash'] ?? null, 'reserved' => $credit['wallet']['reserved'] ?? null,
                'minimum_balance' => $minimum === null ? null : ['amount' => $minimum, 'currency' => $currency],
                'low_balance_threshold' => $threshold !== null ? ['amount' => bcadd($threshold, '0', 2), 'currency' => $currency] : null,
                // The customer chose it (else: twice the minimum balance).
                'low_balance_threshold_custom' => self::amount($wallet['low_balance_threshold']['amount'] ?? null) !== null,
                'minimum_top_up' => ['amount' => $this->funding->minimumTopUp($currency, first: ! $profile->ready_for_service), 'currency' => $currency]]];
    }

    /** @return numeric-string|null CloudBill's decimal string, or null for anything else (never a float) */
    private static function amount(mixed $value): ?string
    {
        return is_string($value) && is_numeric($value) ? $value : null;
    }
}
