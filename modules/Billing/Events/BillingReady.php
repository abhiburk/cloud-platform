<?php

declare(strict_types=1);

namespace Modules\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** CloudBill says the organization's billing account is now ready for service (verified, and funded or approved). */
final readonly class BillingReady
{
    use Dispatchable;

    public function __construct(public string $organizationId) {}
}
