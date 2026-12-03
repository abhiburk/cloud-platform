<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Modules\Billing\CloudBill\CloudBillClient;
use Throwable;
use ValueError;

/**
 * How a resource is billed: hourly (a usage price, the portal's own), or one of CloudBill's recurring billing cycles
 * (monthly, annual, and any the tenant adds there: every 6 months, every 3 years…), charged in advance per period.
 * The cycles come from CloudBill (cached ten minutes); monthly and annual are always known.
 */
final readonly class BillingCycle
{
    public const string HOURLY = 'hourly';

    public const string MONTHLY = 'monthly';

    public const string ANNUAL = 'annual';

    private function __construct(public string $value, public string $intervalUnit, public int $intervalCount, private string $name) {}

    public static function hourly(): self
    {
        return new self(self::HOURLY, 'hour', 1, 'Hourly');
    }

    public static function monthly(): self
    {
        return self::from(self::MONTHLY);
    }

    public static function annual(): self
    {
        return self::from(self::ANNUAL);
    }

    /** @return list<self> hourly, then CloudBill's recurring cycles, shortest first */
    public static function cases(): array
    {
        $recurring = array_map(static fn (array $c): self => new self($c['code'], $c['unit'], $c['count'], $c['name']), self::recurring());
        usort($recurring, static fn (self $a, self $b): int => [$a->days(), $a->value] <=> [$b->days(), $b->value]);

        return [self::hourly(), ...$recurring];
    }

    public static function from(string $value): self
    {
        return self::tryFrom($value) ?? throw new ValueError("\"{$value}\" is not a billing cycle.");
    }

    public static function tryFrom(?string $value): ?self
    {
        foreach (self::cases() as $cycle) {
            if ($cycle->value === $value) {
                return $cycle;
            }
        }

        return null;
    }

    /** Validation: one of the cycles (recurring only: not hourly). */
    public static function rule(bool $recurringOnly = false): In
    {
        return Rule::in(array_values(array_filter(array_map(static fn (self $c): ?string => $recurringOnly && $c->isHourly() ? null : $c->value, self::cases()))));
    }

    public function isHourly(): bool
    {
        return $this->value === self::HOURLY;
    }

    public function is(string $value): bool
    {
        return $this->value === $value;
    }

    /** Whole months in one period (null: hourly, days or weeks). */
    public function months(): ?int
    {
        return match ($this->intervalUnit) {
            'month' => $this->intervalCount,
            'year' => 12 * $this->intervalCount,
            default => null,
        };
    }

    /** A term longer than a month can be paid in monthly instalments, where CloudBill has a commitment for it. */
    public function payableMonthly(): bool
    {
        return ($this->months() ?? 0) > 1;
    }

    /** The CloudBill billing cycle of recurring prices (null: a usage price). */
    public function cloudBillCycle(): ?string
    {
        return $this->isHourly() ? null : $this->value;
    }

    /** One period, in words: hour, month, year, 6 months, 3 years. */
    public function unit(): string
    {
        return $this->intervalCount === 1 ? $this->intervalUnit : "{$this->intervalCount} {$this->intervalUnit}s";
    }

    public function label(): string
    {
        return match ($this->value) {
            self::HOURLY => 'Hourly',
            self::MONTHLY => 'Monthly',
            self::ANNUAL => 'Yearly',
            default => $this->name,
        };
    }

    private function days(): int
    {
        return $this->intervalCount * (['hour' => 0, 'day' => 1, 'week' => 7, 'month' => 30, 'year' => 365][$this->intervalUnit] ?? 0);
    }

    /** @return list<array{code: string, name: string, unit: string, count: int}> CloudBill's active recurring cycles, monthly and annual at least */
    private static function recurring(): array
    {
        $standard = [['code' => self::MONTHLY, 'name' => 'Monthly', 'unit' => 'month', 'count' => 1], ['code' => self::ANNUAL, 'name' => 'Annual', 'unit' => 'year', 'count' => 1]];
        try {
            /** @var list<array{code: string, name: string, unit: string, count: int}> $found */
            $found = Cache::remember('billing.cycles', 600, static function (): array {
                $cycles = [];
                foreach (app(CloudBillClient::class)->get('pricing/billing-cycles')['data'] ?? [] as $c) {
                    if (is_array($c) && ($c['status'] ?? 'active') === 'active' && in_array($c['interval_unit'] ?? null, ['day', 'week', 'month', 'year'], true)
                        && is_string($c['code'] ?? null) && (int) ($c['interval_count'] ?? 0) > 0) {
                        $cycles[] = ['code' => $c['code'], 'name' => (string) ($c['name'] ?? $c['code']), 'unit' => (string) $c['interval_unit'], 'count' => (int) $c['interval_count']];
                    }
                }

                return $cycles;
            });
        } catch (Throwable $exception) {
            report($exception);
            Cache::put('billing.cycles', [], 60);   // CloudBill unreachable: monthly and annual for a minute, not a call per use
            $found = [];
        }
        $codes = array_column($found, 'code');

        return [...$found, ...array_values(array_filter($standard, static fn (array $s): bool => ! in_array($s['code'], $codes, true)))];
    }
}
