<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

/**
 * Which CloudBill price something is sold at: the offering and how it is charged (usage on a meter, or recurring per
 * billing cycle), plus the unit the price is quoted per ("hour" for an hourly meter, "month" for a monthly cycle).
 */
final readonly class PriceReference
{
    public function __construct(
        public string $offering,
        public string $chargeType,
        public ?string $meter,
        public ?string $billingCycle,
        public string $unit,
    ) {}

    /** @return array<string, string> one quote item for the given quantity */
    public function quoteItem(string $quantity): array
    {
        return array_filter(['offering' => $this->offering, 'charge_type' => $this->chargeType, 'meter' => $this->meter,
            'billing_cycle' => $this->billingCycle, 'quantity' => $quantity], static fn (?string $v): bool => $v !== null);
    }

    public function key(): string
    {
        return implode('|', [$this->offering, $this->chargeType, $this->meter ?? '', $this->billingCycle ?? '', $this->unit]);
    }
}
