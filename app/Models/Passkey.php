<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Passkeys\Passkey as BasePasskey;

/** Fortify's passkey model with UUID keys (registered in AppServiceProvider). */
class Passkey extends BasePasskey
{
    use HasUuids;
}
