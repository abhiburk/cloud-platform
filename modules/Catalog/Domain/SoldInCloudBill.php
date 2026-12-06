<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Throwable;

/**
 * A product the platform publishes to CloudBill as one offering (CloudBill ADR-0064; docs/CATALOG_PUBLISHING.md): its
 * prices follow from its offering code and the billing option, never from columns here. CloudBill keeps the prices
 * (`<offering>.hourly` on the meter, `<offering>.term` monthly / yearly, `<offering>.once`); an option staff didn't price
 * is simply not quoted, so ordering refuses it.
 */
trait SoldInCloudBill
{
    /** @return array{code: string, service: string, unit: string, meter: ?string, name?: string}|null its offering; null: not sold on its own */
    abstract public function published(): ?array;

    /**
     * Every offering it is sold as: one, or a custom compute plan's two (per vCPU and per GB of memory).
     *
     * @return list<array{code: string, service: string, unit: string, meter: ?string, name?: string}>
     */
    public function publishedParts(): array
    {
        $p = $this->published();

        return $p === null ? [] : [$p];
    }

    public function offeringCode(): ?string
    {
        return $this->published()['code'] ?? null;
    }

    /** Not billed at all (a network type staff made free): no offering, no price, nothing registered with CloudBill. */
    public function isFree(): bool
    {
        return false;
    }

    /** It can be offered to customers: free, or priced in CloudBill. */
    public function sellable(): bool
    {
        return $this->isFree() || $this->pricedOptions() !== [];
    }

    /**
     * The billing options CloudBill has a price for now ("Hourly", "Monthly"…), for every part it is sold as (a custom
     * plan: options both its parts are priced on); [] : not priced (or CloudBill unreachable).
     *
     * @return list<string>
     */
    public function pricedOptions(): array
    {
        $parts = $this->publishedParts();
        if ($parts === []) {
            return [];
        }
        try {
            $priced = app(Prices::class)->pricedOfferings();
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
        $options = $priced[$parts[0]['code']] ?? [];
        foreach (array_slice($parts, 1) as $part) {
            $options = array_values(array_intersect($options, $priced[$part['code']] ?? []));
        }

        return $options;
    }

    /**
     * The price books it is priced in ("Default" first); a custom plan: the books both its parts are priced in.
     *
     * @return list<string>
     */
    public function pricedBooks(): array
    {
        $parts = $this->publishedParts();
        if ($parts === []) {
            return [];
        }
        try {
            $priced = app(Prices::class)->pricedBooks();
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
        $books = $priced[$parts[0]['code']] ?? [];
        foreach (array_slice($parts, 1) as $part) {
            $books = array_values(array_intersect($books, $priced[$part['code']] ?? []));
        }

        return $books;
    }

    /** Its price by use: per hour on its meter (or per GB for traffic); a one-time service's price. Null: none. */
    public function priceReference(): ?PriceReference
    {
        $p = $this->published();
        if ($p === null) {
            return null;
        }
        if ($this instanceof Extra && $this->kind === Extra::ONE_TIME) {
            return new PriceReference($p['code'], 'one_time', null, null, 'once');
        }

        // Hourly meters end in "hours" ("….hours", "…gb_hours"): priced per hour, about a month is 730 of them.
        return $p['meter'] === null ? null : new PriceReference($p['code'], 'usage', $p['meter'], null, str_ends_with($p['meter'], 'hours') ? 'hour' : 'gb');
    }

    /** Its fixed-term price for a cycle (monthly, yearly…). */
    public function termReference(BillingCycle $cycle): ?PriceReference
    {
        $code = $this->offeringCode();

        return $code === null || ($this instanceof Extra && $this->kind === Extra::ONE_TIME) ? null
            : new PriceReference($code, 'recurring', null, $cycle->cloudBillCycle(), $cycle->unit());
    }
}
