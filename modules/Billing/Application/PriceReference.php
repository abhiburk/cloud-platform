<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

/**
 * Which CloudBill price something is sold at: the offering and how it is charged (usage on a meter, or recurring per
 * billing cycle), the unit the price is quoted per ("hour" for an hourly meter, "month" / "year" for a cycle), and the
 * quantity billed (e.g. a per-vCPU licence on a 4-vCPU machine: 4).
 */
final readonly class PriceReference
{
    /** @param  numeric-string  $quantity */
    public function __construct(
        public string $offering,
        public string $chargeType,
        public ?string $meter,
        public ?string $billingCycle,
        public string $unit,
        public string $quantity = '1',
    ) {}

    /** The same price for another quantity. */
    public function times(int $quantity): self
    {
        return new self($this->offering, $this->chargeType, $this->meter, $this->billingCycle, $this->unit, (string) $quantity);
    }

    /**
     * One quote item covering `$periods` of the unit (e.g. 730 hours) at this reference's quantity.
     *
     * @param  numeric-string  $periods
     * @return array<string, string>
     */
    public function quoteItem(string $periods): array
    {
        $quantity = rtrim(rtrim(bcmul($periods, $this->quantity, 6), '0'), '.');

        return array_filter(['offering' => $this->offering, 'charge_type' => $this->chargeType, 'meter' => $this->meter,
            'billing_cycle' => $this->billingCycle, 'quantity' => $quantity === '' ? '0' : $quantity], static fn (?string $v): bool => $v !== null);
    }

    public function key(): string
    {
        return implode('|', [$this->offering, $this->chargeType, $this->meter ?? '', $this->billingCycle ?? '', $this->unit, $this->quantity]);
    }
}
