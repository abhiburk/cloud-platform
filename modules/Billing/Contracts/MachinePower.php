<?php

declare(strict_types=1);

namespace Modules\Billing\Contracts;

/**
 * Stops and starts an organization's machines for enforcement (Compute implements it; Billing cannot depend on
 * Compute). Both are safe to call again and again: each call does what is still left.
 */
interface MachinePower
{
    /** Requests a stop for every running machine, marking it as stopped for enforcement. True once nothing runs. */
    public function stopAll(string $organizationId): bool;

    /** Starts the machines a suspension stopped and clears their mark. True once none is left to start. */
    public function restartStopped(string $organizationId): bool;
}
