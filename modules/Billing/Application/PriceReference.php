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

    /** @return array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity: string} as stored on a resource */
    public function toArray(): array
    {
        return ['offering' => $this->offering, 'charge_type' => $this->chargeType, 'meter' => $this->meter, 'billing_cycle' => $this->billingCycle, 'unit' => $this->unit, 'quantity' => $this->quantity];
    }

    /** @param  array{offering: string, charge_type: string, meter?: string|null, billing_cycle?: string|null, unit: string, quantity?: string}|null  $stored */
    public static function fromArray(?array $stored): ?self
    {
        return $stored === null ? null : new self($stored['offering'], $stored['charge_type'], $stored['meter'] ?? null, $stored['billing_cycle'] ?? null, $stored['unit'],
            is_numeric($stored['quantity'] ?? null) ? (string) $stored['quantity'] : '1');
    }

    /**
     * The billing cycle to tell CloudBill when a resource's billing changes: a usage price is "hourly" (billed by use),
     * since one offering has both its hourly and its fixed-term prices (CloudBill ADR-0064).
     *
     * @param  array{charge_type?: string, billing_cycle?: string|null}|null  $stored
     */
    public static function cycleOf(?array $stored): ?string
    {
        return $stored === null ? null : ($stored['billing_cycle'] ?? (($stored['charge_type'] ?? null) === 'usage' ? 'hourly' : null));
    }

    public function key(): string
    {
        return implode('|', [$this->offering, $this->chargeType, $this->meter ?? '', $this->billingCycle ?? '', $this->unit, $this->quantity]);
    }
}
