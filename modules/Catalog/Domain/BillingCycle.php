<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

/**
 * How a machine is billed. Hourly: the size's usage price, per hour of existence. Monthly / annual: the size's
 * fixed-term offering, a recurring price charged in advance per period (prepaid: from the wallet). Destroying a
 * fixed-term machine early credits the unused time (CloudBill, ADR-0049).
 */
enum BillingCycle: string
{
    case Hourly = 'hourly';
    case Monthly = 'monthly';
    case Annual = 'annual';

    /** The CloudBill billing cycle of recurring prices (null: a usage price). */
    public function cloudBillCycle(): ?string
    {
        return $this === self::Hourly ? null : $this->value;
    }

    public function unit(): string
    {
        return match ($this) {
            self::Hourly => 'hour',
            self::Monthly => 'month',
            self::Annual => 'year',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Hourly => 'Hourly',
            self::Monthly => 'Monthly',
            self::Annual => 'Yearly',
        };
    }
}
