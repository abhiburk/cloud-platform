<?php

declare(strict_types=1);

namespace Modules\Compute\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Modules\Compute\Application\MachineBandwidth;

final class MeterBandwidthCommand extends Command
{
    protected $signature = 'platform:machines:bandwidth {--hour= : the hour to measure (UTC, e.g. 2026-12-04T10:00); the last full hour when left out}';

    protected $description = 'Measure machines\' traffic for an hour and report the billed GB to CloudBill';

    public function handle(MachineBandwidth $bandwidth): int
    {
        $hour = ($this->option('hour') ? CarbonImmutable::parse((string) $this->option('hour'), 'UTC') : CarbonImmutable::now('UTC')->subHour())->startOfHour();
        try {
            $count = $bandwidth->run($hour);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info("Measured {$count} machines for {$hour->toIso8601ZuluString()}.");

        return self::SUCCESS;
    }
}
