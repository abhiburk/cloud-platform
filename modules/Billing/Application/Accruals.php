<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * Prepaid charges running up since the last invoice (CloudBill's prepaid accruals): what is estimated so far and how
 * much of it the wallet has already paid. Postpaid accounts have none here; their running charges come later.
 */
final readonly class Accruals
{
    public function __construct(private CloudBillClient $cloudBill) {}

    /** @return array{estimated: array{amount: string, currency: string}, charged: array{amount: string, currency: string}} */
    public function of(BillingProfile $profile): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        $rows = $this->cloudBill->get("billing-accounts/{$account}/prepaid-accruals", ['limit' => 100])['data'] ?? [];
        $estimated = $charged = '0.00';
        $currency = (string) $profile->currency;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row) || ($row['billing_account_id'] ?? null) !== $account) {
                continue;
            }
            $currency = (string) ($row['estimated']['currency'] ?? $currency);
            $estimated = bcadd($estimated, self::decimal($row['estimated']['amount'] ?? null), 2);
            $charged = bcadd($charged, self::decimal($row['charged']['amount'] ?? null), 2);
        }

        return ['estimated' => ['amount' => $estimated, 'currency' => $currency], 'charged' => ['amount' => $charged, 'currency' => $currency]];
    }

    /** @return numeric-string */
    private static function decimal(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : '0';
    }
}
