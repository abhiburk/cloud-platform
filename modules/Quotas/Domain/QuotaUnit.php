<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

/** How a resource is measured: things counted, gigabytes, or processor cores. */
enum QuotaUnit: string
{
    case Count = 'count';
    case Gigabytes = 'gb';
    case Cores = 'cores';
}
