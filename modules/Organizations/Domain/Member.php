<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property Role $role
 * @property string|null $current_project_id the project this member works in (null: all)
 * @property array<string, array{email: bool, portal: bool}>|null $notification_preferences see Notifications\Application\Preferences
 * @property CarbonImmutable $created_at
 * @property-read User $user
 * @property-read Organization $organization
 */
class Member extends Model
{
    use HasUuids;

    protected $table = 'organization_members';

    protected $fillable = ['organization_id', 'user_id', 'role'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['role' => Role::class, 'notification_preferences' => 'array', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Set when the request came with an API token: its abilities narrow what the role allows.
     *
     * @var list<string>|null
     */
    public ?array $tokenAbilities = null;

    public function can(Permission $permission): bool
    {
        return $this->role->can($permission) && ($this->tokenAbilities === null || TokenAbility::allow($this->tokenAbilities, $permission));
    }
}
