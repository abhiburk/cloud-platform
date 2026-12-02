<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Notifications\DatabaseNotification;

/**
 * Laravel's database notification, written to the microsecond: entries made in the same second (two notices from one
 * webhook) then list newest first every time, not in whichever order the database picks. Reading stays lenient:
 * older rows to the second still parse.
 */
class InboxNotification extends DatabaseNotification
{
    protected $dateFormat = 'Y-m-d H:i:s.uP';
}
