<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * An API token: a member's, for one organization, with abilities (see Modules\Organizations\Domain\TokenAbility).
 *
 * @property string $id
 * @property string|null $organization_id
 */
class PersonalAccessToken extends SanctumToken
{
    use HasUuids;
}
