<?php

declare(strict_types=1);

namespace Modules\Billing\Contracts;

/**
 * Deletes everything an organization runs, for a termination staff carry out. Spans Compute, Storage and Network, so
 * the app layer implements it. Safe to call again and again: each call starts what is still left, in order.
 */
interface ResourceTeardown
{
    /** True once no machine, volume, snapshot or network is left. */
    public function tearDown(string $organizationId): bool;
}
