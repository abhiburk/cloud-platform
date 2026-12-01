<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $name
 * @property string|null $account_number
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
class Organization extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return HasMany<Member, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /** @return HasMany<Invitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function memberFor(User $user): ?Member
    {
        return $this->members()->where('user_id', $user->id)->first();
    }
}
