<?php

declare(strict_types=1);

namespace Modules\Storage\Domain;

enum VolumeStatus: string
{
    case Creating = 'creating';
    case Available = 'available';
    case Attaching = 'attaching';
    case Attached = 'attached';
    case Detaching = 'detaching';
    case Deleting = 'deleting';
    case Deleted = 'deleted';
    case Failed = 'failed';
    case Resizing = 'resizing';

    /** Still exists: counts towards limits, holds its name, is billed. */
    public function isLive(): bool
    {
        return ! in_array($this, [self::Deleted, self::Failed], true);
    }

    public function isBusy(): bool
    {
        return in_array($this, [self::Creating, self::Attaching, self::Detaching, self::Deleting, self::Resizing], true);
    }
}
