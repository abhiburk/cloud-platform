<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

enum VpcStatus: string
{
    case Creating = 'creating';
    case Ready = 'ready';
    case Deleting = 'deleting';
    case Deleted = 'deleted';
    case Failed = 'failed';

    public function isBusy(): bool
    {
        return in_array($this, [self::Creating, self::Deleting], true);
    }
}
