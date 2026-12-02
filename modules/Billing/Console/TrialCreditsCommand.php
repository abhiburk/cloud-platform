<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\Application\TrialCredits;

/** Hourly: asks CloudBill again for trial credits it could not be asked for; reminds before a trial ends. */
final class TrialCreditsCommand extends Command
{
    protected $signature = 'platform:billing:trial-credits';

    protected $description = 'Retry pending trial credits and remind before trials end';

    public function handle(TrialCredits $trials): int
    {
        $trials->sweep();

        return self::SUCCESS;
    }
}
