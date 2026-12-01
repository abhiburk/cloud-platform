<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

/** CloudStack's network states, as the portal shows them: allocated (no machine yet), implemented (router running). */
enum NetworkStatus: string
{
    case Allocated = 'allocated';
    case Implemented = 'implemented';
    case Deleting = 'deleting';
    case Deleted = 'deleted';

    public function isLive(): bool
    {
        return $this !== self::Deleted;
    }

    public function isBusy(): bool
    {
        return $this === self::Deleting;
    }
}
