<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

#[Signature('platform:simulator:seed')]
#[Description("Create the simulated CloudStack's zones, templates and compute offerings (safe to re-run)")]
final class SeedSimulatorCommand extends Command
{
    public function handle(SimulatedCatalog $catalog): int
    {
        $catalog->seed();
        $this->info('Simulated CloudStack: zones, templates and compute offerings are in place.');

        return self::SUCCESS;
    }
}
