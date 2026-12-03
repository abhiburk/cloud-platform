<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Carbon\CarbonImmutable;

/** The dashboard's chosen period: its first day and its days (oldest first), in the app's time zone. */
final readonly class Period
{
    /** @param  list<CarbonImmutable>  $days */
    private function __construct(public CarbonImmutable $from, public array $days, public string $label) {}

    public static function of(mixed $choice): self
    {
        $today = CarbonImmutable::today();
        [$from, $label] = match ((string) $choice) {
            '30' => [$today->subDays(29), 'last 30 days'],
            'month' => [$today->startOfMonth(), 'this month'],
            default => [$today->subDays(6), 'last 7 days'],
        };
        $days = [];
        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            $days[] = $day;
        }

        return new self($from, $days, $label);
    }

    /**
     * Rows per day for the chart, oldest first.
     *
     * @param  iterable<CarbonImmutable|string|null>  $timestamps
     * @return list<float>
     */
    public function perDay(iterable $timestamps): array
    {
        $counts = array_fill_keys(array_map(static fn (CarbonImmutable $d): string => $d->toDateString(), $this->days), 0.0);
        foreach ($timestamps as $at) {
            $key = $at === null ? null : CarbonImmutable::parse($at)->timezone(config()->string('app.timezone'))->toDateString();
            if ($key !== null && isset($counts[$key])) {
                $counts[$key]++;
            }
        }

        return array_values($counts);
    }
}
