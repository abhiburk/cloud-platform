<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

enum MachineStatus: string
{
    case Provisioning = 'provisioning';
    case Running = 'running';
    case Starting = 'starting';
    case Stopping = 'stopping';
    case Stopped = 'stopped';
    case Rebooting = 'rebooting';
    case Destroying = 'destroying';
    case Destroyed = 'destroyed';
    case Failed = 'failed';
    case Resizing = 'resizing';

    /** Still counts towards limits and holds its name. */
    public function isLive(): bool
    {
        return ! in_array($this, [self::Destroyed, self::Failed], true);
    }

    public function isBusy(): bool
    {
        return in_array($this, [self::Provisioning, self::Starting, self::Stopping, self::Rebooting, self::Destroying, self::Resizing], true);
    }
}
