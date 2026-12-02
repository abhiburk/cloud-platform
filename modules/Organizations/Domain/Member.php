<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property Role $role
 * @property string|null $current_project_id the project this member works in (null: all)
 * @property bool $all_projects false: a member (role "member") works only in the projects listed in member_projects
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
        return ['role' => Role::class, 'all_projects' => 'boolean', 'notification_preferences' => 'array', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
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

    /** @var list<string>|null cache of projectIds() for this request */
    private ?array $projectIdsCache = null;

    /**
     * The projects this member may see and work in, or null for every project: owners, admins and billing members always,
     * and a member unless limited to some (docs/OPEN_ITEMS.md #7c).
     *
     * @return list<string>|null
     */
    public function projectIds(): ?array
    {
        if ($this->role !== Role::Member || $this->all_projects) {
            return null;
        }

        return $this->projectIdsCache ??= array_values(array_map('strval', DB::table('member_projects')->where('member_id', $this->id)->pluck('project_id')->all()));
    }

    public function canUseProject(?string $projectId): bool
    {
        $ids = $this->projectIds();

        return $ids === null || ($projectId !== null && in_array($projectId, $ids, true));
    }
}
