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
 * @property CarbonImmutable|null $close_requested_at
 * @property string|null $close_requested_by
 * @property CarbonImmutable|null $close_after when a requested closing happens (null: not closing)
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $billing_closed_at
 * @property array<string, mixed>|null $final_refund staff's final wallet refund, as CloudBill answered
 * @property CarbonImmutable $created_at
 */
class Organization extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime', 'close_requested_at' => 'immutable_datetime',
            'close_after' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'billing_closed_at' => 'immutable_datetime', 'final_refund' => 'array'];
    }

    /** Asked to close, waiting out the grace period (it can still be cancelled). */
    public function isClosing(): bool
    {
        return $this->close_after !== null && $this->closed_at === null;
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
